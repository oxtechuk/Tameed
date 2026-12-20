<?php

declare(strict_types=1);

namespace Tests\Feature\Modules;

use App\Models\Booking;
use App\Models\Employee;
use App\Models\Lead;
use App\Models\LeadNote;
use App\Modules\AiAssistant\Contracts\LlmProvider;
use App\Modules\AiAssistant\Insights\BusinessInsights;
use App\Modules\AiAssistant\Insights\Forecaster;
use App\Modules\AiAssistant\Models\AssistantConversation;
use App\Modules\AiAssistant\Models\AssistantReport;
use App\Modules\AiAssistant\Providers\AnthropicProvider;
use App\Modules\AiAssistant\Providers\GeminiProvider;
use App\Modules\AiAssistant\Providers\OpenAiProvider;
use App\Modules\AiAssistant\Providers\ProviderFactory;
use App\Modules\AiAssistant\Services\AssistantSettings;
use App\Modules\AiAssistant\Support\LlmResult;
use App\Services\Reports\ReportFilters;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\Models\Permission;
use Tests\RequiresModule;
use Tests\TestCase;

#[RequiresModule('AiAssistant')]
class InternalAssistantTest extends TestCase
{
    use RefreshDatabase;

    private ScriptedInternalLlm $llm;

    protected function setUp(): void
    {
        parent::setUp();

        $this->llm = new ScriptedInternalLlm;
        $this->app->instance(ProviderFactory::class, new class($this->llm) extends ProviderFactory
        {
            public function __construct(private readonly LlmProvider $fake) {}

            public function make(string $provider, ?string $apiKey): LlmProvider
            {
                return $this->fake;
            }
        });

        config(['sitekit.edition' => 'standard']);
    }

    private function connect(array $internal = []): void
    {
        app(AssistantSettings::class)->update(['internal' => $internal], null, 'sk-ant-test-9876');
        app(AssistantSettings::class)->fresh();
    }

    private function toolCall(string $name, array $args, string $id = 'toolu_1'): LlmResult
    {
        $call = ['id' => $id, 'name' => $name, 'args' => $args];

        return new LlmResult('', [$call], [['anthropic' => ['type' => 'thinking', 'thinking' => '', 'signature' => 'sig']], ['functionCall' => $call]], 100, 20);
    }

    private function text(string $text): LlmResult
    {
        return new LlmResult($text, [], [['text' => $text]], 50, 10);
    }

    public function test_chat_requires_the_internal_key(): void
    {
        $sales = Employee::factory()->create();

        $this->actingAs($sales, 'employee')->getJson(route('api.v1.ai-assistant.internal.config'))
            ->assertOk()
            ->assertJsonPath('data.name', 'سالم')
            ->assertJsonPath('data.available', true)
            ->assertJsonPath('data.ready', false);

        $this->actingAs($sales, 'employee')->postJson(route('api.v1.ai-assistant.internal.chat'), ['message' => 'هلا'])->assertStatus(422);
        $this->assertSame([], $this->llm->calls);
    }

    public function test_sales_rep_only_sees_their_own_numbers(): void
    {
        $this->connect();
        $sales = Employee::factory()->create(['name' => 'أحمد']);
        $other = Employee::factory()->create();
        Booking::factory()->count(2)->assignedTo($sales)->create();
        Booking::factory()->count(5)->assignedTo($other)->create();

        // The rep asks for another employee's numbers: the scope is forced to their own.
        $this->llm->queue($this->toolCall('get_report', ['section' => 'overview', 'period_days' => 30, 'employee_id' => $other->id]));
        $this->llm->queue($this->text('عندك طلبين في آخر 30 يوم.'));

        $response = $this->actingAs($sales, 'employee')
            ->postJson(route('api.v1.ai-assistant.internal.chat'), ['message' => 'كم طلب عندي؟'])
            ->assertOk()
            ->assertJsonPath('data.reply', 'عندك طلبين في آخر 30 يوم.')
            ->assertJsonPath('data.cards.0.type', 'kpis');

        $toolResult = $this->llm->calls[1]['contents'][2]['parts'][0]['functionResponse']['response']['result'];
        $this->assertSame('own_work_only', $toolResult['scope']);
        $bookingsKpi = collect($toolResult['kpis'])->first(fn (array $kpi) => $kpi['value'] === 2);
        $this->assertNotNull($bookingsKpi, 'Overview should count only the rep\'s 2 bookings.');

        // The Claude thinking block is replayed unchanged in the next request.
        $this->assertSame('thinking', $this->llm->calls[1]['contents'][1]['parts'][0]['anthropic']['type']);
        $this->assertStringContainsString('أحمد', $this->llm->calls[0]['system']);
        $this->assertStringContainsString('أرقامه وطلباته فقط', $this->llm->calls[0]['system']);

        $conversation = AssistantConversation::query()->where('session_id', $response->json('data.session_id'))->firstOrFail();
        $this->assertSame(AssistantConversation::AUDIENCE_INTERNAL, $conversation->audience);
        $this->assertSame($sales->id, $conversation->employee_id);
        $this->assertSame('كم طلب عندي؟', $conversation->title);
    }

    public function test_all_time_reports_start_at_the_first_booking(): void
    {
        $this->connect();
        $admin = Employee::factory()->admin()->create();
        Booking::factory()->assignedTo($admin)->create(['created_at' => now()->subYears(4)]);
        Booking::factory()->assignedTo($admin)->create();

        $this->llm->queue($this->toolCall('get_report', ['section' => 'overview', 'all_time' => true]));
        $this->llm->queue($this->text('ملخص كل الفترة.'));

        $this->actingAs($admin, 'employee')
            ->postJson(route('api.v1.ai-assistant.internal.chat'), ['message' => 'لخص التقرير لكل الفترة'])
            ->assertOk();

        $toolResult = $this->toolResult(1);
        $this->assertSame(now()->subYears(4)->toDateString(), $toolResult['range']['from']);
        $this->assertNotNull(collect($toolResult['kpis'])->first(fn (array $kpi) => $kpi['value'] === 2), 'All time should count both bookings.');
    }

    public function test_conversations_are_private_to_their_employee(): void
    {
        $this->connect();
        $owner = Employee::factory()->create();
        $this->llm->queue($this->text('أهلاً'));
        $sessionId = $this->actingAs($owner, 'employee')
            ->postJson(route('api.v1.ai-assistant.internal.chat'), ['message' => 'هلا'])
            ->json('data.session_id');

        $this->actingAs($owner, 'employee')->getJson(route('api.v1.ai-assistant.internal.conversations.show', $sessionId))
            ->assertOk()
            ->assertJsonPath('data.messages.1.content', 'أهلاً');

        $intruder = Employee::factory()->create();
        $this->actingAs($intruder, 'employee')->getJson(route('api.v1.ai-assistant.internal.conversations.show', $sessionId))->assertNotFound();
        $this->actingAs($intruder, 'employee')->getJson(route('api.v1.ai-assistant.internal.conversations'))->assertOk()->assertJsonCount(0, 'data');

        // Sending the same session id from another account starts a new conversation.
        $this->llm->queue($this->text('أهلاً بك'));
        $newSession = $this->actingAs($intruder, 'employee')
            ->postJson(route('api.v1.ai-assistant.internal.chat'), ['session_id' => $sessionId, 'message' => 'هلا'])
            ->json('data.session_id');
        $this->assertNotSame($sessionId, $newSession);

        // Internal conversations are hidden from the customer transcripts list.
        $admin = Employee::factory()->admin()->create();
        $this->actingAs($admin, 'employee')->getJson(route('api.v1.ai-assistant.conversations'))->assertOk()->assertJsonPath('meta.total', 0);
    }

    public function test_sales_access_can_be_turned_off(): void
    {
        $this->connect(['allow_sales' => false]);

        $this->actingAs(Employee::factory()->create(), 'employee')
            ->postJson(route('api.v1.ai-assistant.internal.chat'), ['message' => 'هلا'])
            ->assertForbidden();

        $this->llm->queue($this->text('تمام'));
        $this->actingAs(Employee::factory()->admin()->create(), 'employee')
            ->postJson(route('api.v1.ai-assistant.internal.chat'), ['message' => 'هلا'])
            ->assertOk();
    }

    public function test_enterprise_tools_exist_only_on_the_enterprise_edition(): void
    {
        $this->connect();
        $admin = Employee::factory()->admin()->create();

        $this->llm->queue($this->text('تمام'));
        $this->actingAs($admin, 'employee')->postJson(route('api.v1.ai-assistant.internal.chat'), ['message' => 'توقع الإيراد'])->assertOk();
        $standard = array_column($this->llm->calls[0]['tools'], 'name');
        $this->assertContains('analyze_lost_bookings', $standard);
        $this->assertNotContains('forecast_business', $standard);
        $this->assertNotContains('generate_pdf_report', $standard);

        config(['sitekit.edition' => 'enterprise']);
        $this->llm->queue($this->text('تمام'));
        $this->actingAs($admin, 'employee')->postJson(route('api.v1.ai-assistant.internal.chat'), ['message' => 'توقع الإيراد'])->assertOk();
        $enterprise = array_column($this->llm->calls[1]['tools'], 'name');
        $this->assertContains('forecast_business', $enterprise);
        $this->assertContains('predict_campaign', $enterprise);
        $this->assertContains('generate_pdf_report', $enterprise);
    }

    public function test_lost_reasons_analysis_counts_bank_rejections(): void
    {
        Booking::factory()->count(3)->status('lost_rejected_simah')->create(['monthly_installment' => 5200]);
        Booking::factory()->status('lost_no_answer')->create();
        Booking::factory()->count(2)->status('received')->create(['monthly_installment' => 3000]);
        Booking::factory()->status('new')->create();

        $filters = new ReportFilters(CarbonImmutable::today()->subDays(29)->startOfDay(), CarbonImmutable::today()->endOfDay());
        $analysis = app(BusinessInsights::class)->lostReasons($filters, true);

        $this->assertSame(7, $analysis['bookings']);
        $this->assertSame(4, $analysis['lost']);
        $this->assertSame(3, $analysis['bank_rejections']);
        $this->assertEquals(75.0, $analysis['bank_rejection_share_of_lost_percent']);
        $this->assertSame('lost_rejected_simah', $analysis['reasons'][0]['status']);
        $this->assertEquals(33.3, $analysis['win_rate_percent']);
        $this->assertEquals(5200, $analysis['finance_profile']['bank_rejected']['avg_monthly_installment']);
        $this->assertEquals(3000, $analysis['finance_profile']['won']['avg_monthly_installment']);
    }

    public function test_forecaster_follows_trend_and_widens_the_range(): void
    {
        $values = [10, 12, 14, 16, 18, 20, 22, 24, 26, 28, 30, 32];
        $result = app(Forecaster::class)->forecast($values, 3);

        $this->assertSame('holt_damped', $result['method']);
        $this->assertGreaterThan(32, $result['points'][0]['value']);
        $this->assertGreaterThanOrEqual($result['points'][0]['value'], $result['points'][2]['value']);
        foreach ($result['points'] as $point) {
            $this->assertGreaterThanOrEqual($point['value'], $point['high']);
            $this->assertLessThanOrEqual($point['value'], $point['low']);
        }

        $this->assertSame('average', app(Forecaster::class)->forecast([5, 7], 2)['method']);
    }

    public function test_revenue_forecast_uses_closed_deals_by_closing_month(): void
    {
        foreach (range(1, 8) as $monthsAgo) {
            $closedAt = now()->startOfMonth()->subMonths($monthsAgo)->addDays(5);
            $booking = Booking::factory()->status('received')->create(['net_commission' => 1000 * (9 - $monthsAgo)]);
            $booking->forceFill(['created_at' => $closedAt->copy()->subDays(20), 'delivered_at' => $closedAt, 'updated_at' => $closedAt])->saveQuietly();
        }

        $scope = new ReportFilters(CarbonImmutable::today(), CarbonImmutable::today());
        $forecast = app(BusinessInsights::class)->forecast('revenue', 3, 12, $scope);

        $this->assertSame(8, $forecast['history_months_used']);
        $this->assertEquals(8000, end($forecast['history'])['value']);
        $this->assertCount(3, $forecast['forecast']);
        $this->assertGreaterThan(8000, $forecast['forecast'][0]['value']);
        $this->assertSame('low', $forecast['confidence']); // under 9 months of history
    }

    public function test_campaign_prediction_uses_similar_campaigns(): void
    {
        $campaign = fn (string $name, string $status, int $count, string $channel = 'Snapchat Ads') => Booking::factory()->count($count)->status($status)
            ->create(['utm_campaign' => $name, 'marketing_channel' => $channel]);

        $campaign('ramadan-snap-2025', 'received', 6);
        $campaign('ramadan-snap-2025', 'lost_no_answer', 2);
        $campaign('summer-tiktok', 'received', 1, 'TikTok Ads');
        $campaign('summer-tiktok', 'lost_rejected_simah', 5, 'TikTok Ads');

        $scope = new ReportFilters(CarbonImmutable::today()->subDays(364)->startOfDay(), CarbonImmutable::today()->endOfDay());
        $prediction = app(BusinessInsights::class)->predictCampaign('ramadan-snap-2026', 'Snapchat', $scope);

        $this->assertSame('similar_campaigns', $prediction['basis']);
        $this->assertSame(['ramadan-snap-2025'], array_column($prediction['similar_campaigns'], 'campaign'));
        $this->assertGreaterThan(50, $prediction['expected_win_rate_percent']);
        $this->assertNull($prediction['already_running']);
        $this->assertSame('low', $prediction['confidence']);
    }

    public function test_pdf_reports_are_enterprise_only_and_private(): void
    {
        Storage::fake('local');
        $this->connect();
        $owner = Employee::factory()->admin()->create();

        $this->actingAs($owner, 'employee')->postJson(route('api.v1.ai-assistant.internal.reports.store'), ['kind' => 'forecast'])->assertForbidden();

        config(['sitekit.edition' => 'enterprise']);
        Booking::factory()->count(2)->status('lost_rejected_finance_terms')->create(['utm_campaign' => 'eid-meta']);

        $url = $this->actingAs($owner, 'employee')
            ->postJson(route('api.v1.ai-assistant.internal.reports.store'), ['kind' => 'business_review', 'months_ahead' => 2])
            ->assertCreated()
            ->json('data.url');

        $report = AssistantReport::firstOrFail();
        Storage::disk('local')->assertExists($report->path);
        $this->assertStringStartsWith('%PDF', Storage::disk('local')->get($report->path));

        $this->actingAs($owner, 'employee')->get($url)->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->actingAs(Employee::factory()->create(), 'employee')->get($url)->assertNotFound();
    }

    /**
     * @return array<string, mixed> the tool result the model received in the given request
     */
    private function toolResult(int $call): array
    {
        return $this->llm->calls[$call]['contents'][2]['parts'][0]['functionResponse']['response']['result'];
    }

    private function salesWithLeads(): Employee
    {
        Permission::findOrCreate('manage-leads', 'employee');
        $sales = Employee::factory()->create();
        $sales->givePermissionTo('manage-leads');

        return $sales;
    }

    public function test_lead_profile_returns_the_reps_own_lead_with_notes_and_requests(): void
    {
        $this->connect();
        $sales = $this->salesWithLeads();
        $other = Employee::factory()->create();

        $lead = Lead::factory()->assignedTo($sales)->create(['client_name' => 'خالد العتيبي', 'client_phone' => '0551112233']);
        Booking::factory()->assignedTo($sales)->status('waiting_documents')->create(['client_phone' => '0551112233', 'follow_up_at' => now()->subDays(2)]);
        Booking::factory()->assignedTo($other)->create(['client_phone' => '0551112233']);
        LeadNote::create(['lead_id' => $lead->id, 'employee_id' => $sales->id, 'body' => 'العميل طلب يأجل للشهر الجاي', 'source' => 'manual']);

        // Searched by phone in another format: +966 and spaces.
        $this->llm->queue($this->toolCall('lead_profile', ['query' => '+966 55 111 2233']));
        $this->llm->queue($this->text('خالد في انتظار المستندات.'));

        $this->actingAs($sales, 'employee')
            ->postJson(route('api.v1.ai-assistant.internal.chat'), ['message' => 'لخّص وضع خالد'])
            ->assertOk()
            ->assertJsonPath('data.cards.0.type', 'lead')
            ->assertJsonPath('data.cards.0.lead_id', $lead->id)
            ->assertJsonPath('data.cards.0.bookings', 1);

        $result = $this->toolResult(1);
        $this->assertSame($lead->id, $result['lead']['lead_id']);
        $this->assertSame('assigned_to_you_only', $result['bookings_scope']);
        $this->assertCount(1, $result['bookings'], 'Another rep\'s request for the same client stays hidden.');
        $this->assertTrue($result['follow_up']['follow_up_overdue']);
        $this->assertSame('العميل طلب يأجل للشهر الجاي', $result['notes'][0]['body']);
    }

    public function test_lead_profile_hides_other_reps_leads_and_lists_ambiguous_matches(): void
    {
        $this->connect();
        $sales = $this->salesWithLeads();
        $other = Employee::factory()->create();
        $foreign = Lead::factory()->assignedTo($other)->create(['client_name' => 'سعد الحربي']);
        Lead::factory()->assignedTo($sales)->create(['client_name' => 'محمد سالم']);
        Lead::factory()->assignedTo($sales)->create(['client_name' => 'محمد فهد']);

        $this->llm->queue($this->toolCall('lead_profile', ['lead_id' => $foreign->id]));
        $this->llm->queue($this->text('مش متاح.'));
        $this->actingAs($sales, 'employee')->postJson(route('api.v1.ai-assistant.internal.chat'), ['message' => 'وضع سعد؟'])->assertOk();
        $this->assertSame('العميل غير موجود أو غير مسند إليك.', $this->toolResult(1)['error']);

        $this->llm->queue($this->toolCall('lead_profile', ['query' => 'محمد']));
        $this->llm->queue($this->text('تقصد مين؟'));
        $this->actingAs($sales, 'employee')->postJson(route('api.v1.ai-assistant.internal.chat'), ['message' => 'وضع محمد؟'])->assertOk();
        $result = $this->toolResult(3);
        $this->assertTrue($result['multiple_matches']);
        $this->assertCount(2, $result['matches']);

        // Without the leads permission the tool refuses, even for the rep's own data.
        $noAccess = Employee::factory()->create();
        $this->llm->queue($this->toolCall('lead_profile', ['query' => 'محمد']));
        $this->llm->queue($this->text('مش متاح.'));
        $this->actingAs($noAccess, 'employee')->postJson(route('api.v1.ai-assistant.internal.chat'), ['message' => 'وضع محمد؟'])->assertOk();
        $this->assertSame('لا تملك صلاحية الاطلاع على ملفات العملاء.', $this->toolResult(5)['error']);
    }

    public function test_salem_runs_on_the_store_gemini_key_without_a_separate_key(): void
    {
        $admin = Employee::factory()->admin()->create();

        // Only the customer assistant's Gemini key is set.
        $this->actingAs($admin, 'employee')->putJson(route('api.v1.ai-assistant.settings.update'), [
            'api_key' => 'AIza-store-key-4321',
            'settings' => ['internal' => ['provider' => 'gemini', 'model' => 'gemini-flash-latest']],
        ])->assertOk()
            ->assertJsonPath('data.internal_ready', true)
            ->assertJsonPath('data.internal_api_key.configured', false)
            ->assertJsonPath('data.catalog.internal_providers.gemini.shares_store_key', true);

        $settings = app(AssistantSettings::class)->fresh();
        $this->assertSame('AIza-store-key-4321', $settings->internalProviderKey());
        $this->assertInstanceOf(GeminiProvider::class, (new ProviderFactory)->make('gemini', null));

        $this->llm->queue($this->text('أهلاً، أنا سالم.'));
        $this->actingAs(Employee::factory()->create(), 'employee')
            ->postJson(route('api.v1.ai-assistant.internal.chat'), ['message' => 'هلا'])
            ->assertOk()
            ->assertJsonPath('data.reply', 'أهلاً، أنا سالم.');

        // Claude still needs its own key: switching to it without one turns سالم off.
        $settings->update(['internal' => ['provider' => 'anthropic']]);
        $this->assertFalse($settings->fresh()->isInternalReady());
    }

    public function test_admin_sets_internal_provider_without_exposing_the_key(): void
    {
        $admin = Employee::factory()->admin()->create();

        $response = $this->actingAs($admin, 'employee')->putJson(route('api.v1.ai-assistant.settings.update'), [
            'internal_api_key' => 'sk-proj-secret-5555',
            'settings' => ['internal' => ['provider' => 'openai', 'model' => 'gpt-5', 'allow_sales' => false, 'effort' => 'high']],
        ])->assertOk();

        $this->assertStringNotContainsString('sk-proj-secret-5555', $response->getContent());
        $response->assertJsonPath('data.internal_api_key.masked', '••••5555')
            ->assertJsonPath('data.internal_ready', true)
            ->assertJsonPath('data.settings.internal.provider', 'openai')
            ->assertJsonPath('data.settings.internal.allow_sales', false)
            ->assertJsonPath('data.settings.internal.max_tool_rounds', 6);

        // The customer (Gemini) key is untouched.
        $response->assertJsonPath('data.api_key.configured', false);

        $this->actingAs($admin, 'employee')->putJson(route('api.v1.ai-assistant.settings.update'), [
            'settings' => ['internal' => ['provider' => 'mistral']],
        ])->assertUnprocessable();
    }

    public function test_anthropic_provider_maps_tools_thinking_and_results(): void
    {
        Http::preventStrayRequests();
        Http::fake([
            'api.anthropic.com/v1/messages' => Http::response([
                'content' => [
                    ['type' => 'thinking', 'thinking' => '', 'signature' => 'abc'],
                    ['type' => 'text', 'text' => 'هشوف التقرير.'],
                    ['type' => 'tool_use', 'id' => 'toolu_9', 'name' => 'get_report', 'input' => ['section' => 'overview']],
                ],
                'stop_reason' => 'tool_use',
                'usage' => ['input_tokens' => 40, 'cache_read_input_tokens' => 60, 'output_tokens' => 12],
            ]),
        ]);

        $contents = [
            ['role' => 'user', 'parts' => [['text' => 'أداء الشهر؟']]],
            ['role' => 'model', 'parts' => [['anthropic' => ['type' => 'thinking', 'thinking' => '', 'signature' => 'old']], ['functionCall' => ['id' => 'toolu_1', 'name' => 'pipeline_snapshot', 'args' => []]]]],
            ['role' => 'user', 'parts' => [['functionResponse' => ['name' => 'pipeline_snapshot', 'id' => 'toolu_1', 'response' => ['result' => ['open_bookings' => 3]]]]]],
        ];
        $tools = [['name' => 'get_report', 'description' => 'd', 'parameters' => ['type' => 'OBJECT', 'properties' => ['section' => ['type' => 'STRING']], 'required' => ['section']]]];

        $result = (new AnthropicProvider('sk-ant-x'))->generate('system', $contents, $tools, ['model' => 'claude-opus-5-5', 'effort' => 'medium', 'max_output_tokens' => 4000]);

        $this->assertSame('هشوف التقرير.', $result->text);
        $this->assertSame([['id' => 'toolu_9', 'name' => 'get_report', 'args' => ['section' => 'overview']]], $result->functionCalls);
        $this->assertSame('abc', $result->rawParts[0]['anthropic']['signature']);
        $this->assertSame(100, $result->tokensIn);

        Http::assertSent(function (HttpRequest $request) {
            $messages = $request['messages'];

            return $request->hasHeader('x-api-key', 'sk-ant-x')
                && $request->hasHeader('anthropic-version', AnthropicProvider::API_VERSION)
                && $request['model'] === 'claude-opus-5-5'
                && $request['output_config']['effort'] === 'medium'
                && $request['fallbacks'] === 'default'
                && ! isset($request['temperature'])
                && $request['tools'][0]['input_schema']['properties']['section']['type'] === 'string'
                && $messages[1]['content'][0] === ['type' => 'thinking', 'thinking' => '', 'signature' => 'old']
                && $messages[1]['content'][1]['type'] === 'tool_use'
                && $messages[2]['content'][0]['type'] === 'tool_result'
                && $messages[2]['content'][0]['tool_use_id'] === 'toolu_1'
                && json_decode($messages[2]['content'][0]['content'], true) === ['open_bookings' => 3];
        });
    }

    public function test_openai_provider_maps_tool_calls(): void
    {
        Http::preventStrayRequests();
        Http::fake([
            'api.openai.com/v1/chat/completions' => Http::response([
                'choices' => [['message' => ['role' => 'assistant', 'content' => null, 'tool_calls' => [
                    ['id' => 'call_7', 'type' => 'function', 'function' => ['name' => 'forecast_business', 'arguments' => '{"metric":"revenue"}']],
                ]], 'finish_reason' => 'tool_calls']],
                'usage' => ['prompt_tokens' => 30, 'completion_tokens' => 9],
            ]),
        ]);

        $contents = [
            ['role' => 'user', 'parts' => [['text' => 'توقع']]],
            ['role' => 'model', 'parts' => [['functionCall' => ['id' => 'call_1', 'name' => 'pipeline_snapshot', 'args' => []]]]],
            ['role' => 'user', 'parts' => [['functionResponse' => ['name' => 'pipeline_snapshot', 'id' => 'call_1', 'response' => ['result' => ['ok' => true]]]]]],
        ];

        $result = (new OpenAiProvider('sk-proj-x'))->generate('system', $contents, [['name' => 'forecast_business', 'description' => 'd']], ['model' => 'gpt-5', 'effort' => 'low']);

        $this->assertSame([['id' => 'call_7', 'name' => 'forecast_business', 'args' => ['metric' => 'revenue']]], $result->functionCalls);
        $this->assertSame(30, $result->tokensIn);

        Http::assertSent(fn (HttpRequest $request) => $request->hasHeader('Authorization', 'Bearer sk-proj-x')
            && $request['messages'][0] === ['role' => 'system', 'content' => 'system']
            && $request['messages'][2]['tool_calls'][0]['id'] === 'call_1'
            && $request['messages'][3] === ['role' => 'tool', 'tool_call_id' => 'call_1', 'content' => '{"ok":true}']
            && $request['reasoning_effort'] === 'low'
            && $request['tools'][0]['function']['parameters']['type'] === 'object');
    }
}

/**
 * Scripted provider for the internal assistant: returns queued results and records every call.
 */
class ScriptedInternalLlm implements LlmProvider
{
    /** @var list<LlmResult> */
    private array $queue = [];

    /** @var list<array{system: string, contents: array, tools: array, options: array}> */
    public array $calls = [];

    public function queue(LlmResult $result): void
    {
        $this->queue[] = $result;
    }

    public function name(): string
    {
        return 'scripted';
    }

    public function generate(string $system, array $contents, array $tools, array $options = []): LlmResult
    {
        $this->calls[] = compact('system', 'contents', 'tools', 'options');

        return array_shift($this->queue) ?? new LlmResult('…', [], [['text' => '…']]);
    }

    public function testConnection(?string $apiKey = null): array
    {
        return ['ok' => true, 'message' => 'ok', 'models' => []];
    }
}
