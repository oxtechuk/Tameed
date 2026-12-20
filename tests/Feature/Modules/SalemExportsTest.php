<?php

declare(strict_types=1);

namespace Tests\Feature\Modules;

use App\Models\Booking;
use App\Models\Employee;
use App\Models\Lead;
use App\Modules\AiAssistant\Insights\XlsxWriter;
use App\Modules\AiAssistant\Models\AssistantReport;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\RequiresModule;
use Tests\TestCase;
use ZipArchive;

/**
 * سالم page: Excel exports (every edition) and the "سالم يقترح" briefing.
 */
#[RequiresModule('AiAssistant')]
class SalemExportsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        config(['sitekit.edition' => 'standard']);
    }

    /**
     * @return array<string, string> sheet XML keyed by sheet name
     */
    private function sheets(AssistantReport $report): array
    {
        $file = tempnam(sys_get_temp_dir(), 'xlsx-test');
        file_put_contents($file, Storage::disk('local')->get($report->path));

        $zip = new ZipArchive;
        $this->assertTrue($zip->open($file) === true, 'The export is a valid zip/xlsx file.');
        preg_match_all('/<sheet name="([^"]+)"/u', (string) $zip->getFromName('xl/workbook.xml'), $names);

        $sheets = [];
        foreach ($names[1] as $index => $name) {
            $sheets[html_entity_decode($name)] = (string) $zip->getFromName('xl/worksheets/sheet'.($index + 1).'.xml');
        }
        $zip->close();
        @unlink($file);

        return $sheets;
    }

    public function test_sales_rep_exports_excel_on_the_standard_edition_with_only_their_leads(): void
    {
        $sales = Employee::factory()->create();
        $other = Employee::factory()->create();
        Lead::factory()->assignedTo($sales)->create(['client_name' => 'عميل سالم الأول']);
        Lead::factory()->assignedTo($other)->create(['client_name' => 'عميل موظف آخر']);
        Booking::factory()->count(2)->assignedTo($sales)->create();

        $this->actingAs($sales, 'employee')->getJson(route('api.v1.ai-assistant.internal.config'))
            ->assertOk()
            ->assertJsonPath('data.report_kinds', [])
            ->assertJsonPath('data.export_sections.leads', 'قائمة العملاء');

        $response = $this->actingAs($sales, 'employee')->postJson(route('api.v1.ai-assistant.internal.exports.store'), [
            'sections' => ['overview', 'leads'],
            'period_days' => 30,
        ])->assertCreated()->assertJsonPath('data.format', 'xlsx');

        $report = AssistantReport::findOrFail($response->json('data.id'));
        $this->assertSame('own', $report->params['scope']);

        $sheets = $this->sheets($report);
        $this->assertArrayHasKey('الملخص', $sheets);
        $this->assertArrayHasKey('العملاء', $sheets);
        $this->assertStringContainsString('rightToLeft="1"', $sheets['العملاء']);
        $this->assertStringContainsString('عميل سالم الأول', $sheets['العملاء']);
        $this->assertStringNotContainsString('عميل موظف آخر', $sheets['العملاء'], 'A rep never exports another rep\'s leads.');

        // The file downloads as xlsx for its owner only.
        $this->actingAs($sales, 'employee')->get($report->downloadUrl())
            ->assertOk()
            ->assertHeader('Content-Type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        $this->actingAs($other, 'employee')->get($report->downloadUrl())->assertNotFound();

        $this->actingAs($sales, 'employee')->getJson(route('api.v1.ai-assistant.internal.reports'))
            ->assertOk()
            ->assertJsonPath('data.0.format', 'xlsx');
    }

    public function test_export_rejects_unknown_sections_and_pdf_stays_enterprise_only(): void
    {
        $admin = Employee::factory()->admin()->create();

        $this->actingAs($admin, 'employee')->postJson(route('api.v1.ai-assistant.internal.exports.store'), ['sections' => ['salaries']])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('sections.0');

        $this->actingAs($admin, 'employee')->postJson(route('api.v1.ai-assistant.internal.reports.store'), ['kind' => 'forecast'])
            ->assertForbidden();
    }

    public function test_briefing_suggests_overdue_follow_ups_and_the_win_rate(): void
    {
        $sales = Employee::factory()->create();
        Booking::factory()->assignedTo($sales)->status('waiting_documents')->create(['follow_up_at' => now()->subDays(3)]);
        Booking::factory()->assignedTo($sales)->status('received')->create();

        $items = collect($this->actingAs($sales, 'employee')->getJson(route('api.v1.ai-assistant.internal.briefing'))
            ->assertOk()
            ->json('data'))->keyBy('key');

        $this->assertSame(1, $items['overdue_follow_ups']['value']);
        $this->assertSame('danger', $items['overdue_follow_ups']['tone']);
        $this->assertNotEmpty($items['overdue_follow_ups']['prompt']);
        $this->assertTrue($items->has('win_rate'));
        $this->assertFalse($items->has('unassigned_leads'), 'Unassigned leads are a manager suggestion.');
    }

    public function test_xlsx_writer_escapes_text_and_keeps_sheet_names_valid(): void
    {
        $book = (new XlsxWriter)
            ->addSheet('تقرير: الفريق/الشهر [1]', [[['v' => 'A & <B>', 's' => XlsxWriter::STYLE_HEADER]], [1234.5, "سطر\x01"]], 1)
            ->addSheet('تقرير: الفريق/الشهر [1]', []);

        $file = tempnam(sys_get_temp_dir(), 'xlsx-test');
        file_put_contents($file, $book->toString());
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($file) === true);

        $workbook = (string) $zip->getFromName('xl/workbook.xml');
        $this->assertStringNotContainsString('[', $workbook);
        $this->assertStringContainsString(' (2)"', $workbook, 'Duplicate sheet names get a suffix.');

        $sheet = (string) $zip->getFromName('xl/worksheets/sheet1.xml');
        $this->assertStringContainsString('A &amp; &lt;B&gt;', $sheet);
        $this->assertStringContainsString('<v>1234.5</v>', $sheet);
        $this->assertStringNotContainsString("\x01", $sheet);
        $this->assertNotFalse(simplexml_load_string($sheet), 'The sheet XML is well-formed.');
        $zip->close();
        @unlink($file);
    }
}
