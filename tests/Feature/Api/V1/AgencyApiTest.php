<?php

declare(strict_types=1);

namespace Tests\Feature\Api\V1;

use App\Models\Car;
use App\Models\Employee;
use App\Modules\Agency\Models\Agency;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AgencyApiTest extends TestCase
{
    use RefreshDatabase;

    private Employee $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = Employee::factory()->admin()->create();
    }

    public function test_guest_cannot_access_agencies(): void
    {
        $this->getJson(route('api.v1.agencies.index'))->assertUnauthorized();
        $this->getJson(route('api.v1.agency-cars.index'))->assertUnauthorized();
    }

    public function test_access_requires_the_manage_agencies_permission(): void
    {
        $employee = Employee::factory()->create();
        $agency = Agency::factory()->create();
        $car = Car::factory()->create();

        $this->actingAs($employee, 'employee');
        $this->getJson(route('api.v1.agencies.index'))->assertForbidden();
        $this->getJson(route('api.v1.agency-cars.index'))->assertForbidden();
        $this->postJson(route('api.v1.agencies.store'), ['name' => 'Blocked'])->assertForbidden();
        $this->putJson(route('api.v1.agencies.cars.update', [$agency, $car]), ['quantity' => 1])->assertForbidden();
        $this->deleteJson(route('api.v1.agencies.cars.destroy', [$agency, $car]))->assertForbidden();
        $this->deleteJson(route('api.v1.agencies.destroy', $agency))->assertForbidden();

        // The permission itself is created by the module migration.
        $employee->givePermissionTo('manage-agencies');
        $this->getJson(route('api.v1.agencies.index'))->assertOk();
    }

    public function test_agency_can_be_created_updated_and_deleted(): void
    {
        $this->actingAs($this->admin, 'employee');

        $id = $this->postJson(route('api.v1.agencies.store'), ['name' => 'توكيل الجميح', 'phone' => '0500000000'])
            ->assertCreated()
            ->assertJsonPath('data.name', 'توكيل الجميح')
            ->assertJsonPath('data.cars_quantity', 0)
            ->json('data.id');

        $this->putJson(route('api.v1.agencies.update', $id), ['name' => 'شركة الجميح'])
            ->assertOk()
            ->assertJsonPath('data.name', 'شركة الجميح');

        $this->deleteJson(route('api.v1.agencies.destroy', $id))->assertOk();
        $this->assertDatabaseMissing('agencies', ['id' => $id]);
    }

    public function test_agency_name_is_required_and_unique_but_can_be_kept_on_update(): void
    {
        $agency = Agency::factory()->create(['name' => 'Aljomaih']);
        $this->actingAs($this->admin, 'employee');

        $this->postJson(route('api.v1.agencies.store'), [])->assertUnprocessable()->assertJsonStructure(['errors' => ['name']]);
        $this->postJson(route('api.v1.agencies.store'), ['name' => 'Aljomaih'])->assertUnprocessable();
        $this->putJson(route('api.v1.agencies.update', $agency), ['name' => 'Aljomaih'])->assertOk();
    }

    public function test_agencies_report_their_car_counts_and_total_quantity(): void
    {
        $agency = Agency::factory()->create();
        $agency->cars()->attach(Car::factory()->create(), ['quantity' => 3]);
        $agency->cars()->attach(Car::factory()->create(), ['quantity' => 5]);

        $this->actingAs($this->admin, 'employee')
            ->getJson(route('api.v1.agencies.index', ['all' => 1]))
            ->assertOk()
            ->assertJsonPath('data.0.cars_count', 2)
            ->assertJsonPath('data.0.cars_quantity', 8);
    }

    public function test_car_shows_every_agency_holding_it_and_relinking_replaces_the_quantity(): void
    {
        $car = Car::factory()->create();
        $first = Agency::factory()->create();
        $second = Agency::factory()->create();
        $this->actingAs($this->admin, 'employee');

        $this->putJson(route('api.v1.agencies.cars.update', [$first, $car]), ['quantity' => 2])->assertOk();
        $this->putJson(route('api.v1.agencies.cars.update', [$second, $car]), ['quantity' => 4])->assertOk();
        $this->putJson(route('api.v1.agencies.cars.update', [$first, $car]), ['quantity' => 7])
            ->assertOk()
            ->assertJsonPath('data.total_quantity', 11)
            ->assertJsonCount(2, 'data.agencies');

        $this->assertDatabaseCount('agency_car', 2);

        $this->deleteJson(route('api.v1.agencies.cars.destroy', [$first, $car]))->assertOk();
        $this->assertDatabaseMissing('agency_car', ['agency_id' => $first->id]);
        $this->assertDatabaseHas('agency_car', ['agency_id' => $second->id, 'quantity' => 4]);
    }

    public function test_quantity_must_be_a_positive_integer(): void
    {
        $agency = Agency::factory()->create();
        $car = Car::factory()->create();
        $this->actingAs($this->admin, 'employee');

        foreach ([null, 0, -1, 'abc', 1.5] as $quantity) {
            $this->putJson(route('api.v1.agencies.cars.update', [$agency, $car]), ['quantity' => $quantity])
                ->assertUnprocessable();
        }

        $this->assertDatabaseCount('agency_car', 0);
    }

    public function test_cars_can_be_filtered_by_agency_assignment_and_search(): void
    {
        $linked = Car::factory()->create(['model' => 'Camry-Linked']);
        $free = Car::factory()->create(['model' => 'Sonata-Free']);
        $agency = Agency::factory()->create();
        $agency->cars()->attach($linked, ['quantity' => 1]);
        $this->actingAs($this->admin, 'employee');

        foreach ([['agency_id' => $agency->id], ['assigned' => 1], ['search' => 'Camry-Linked']] as $filter) {
            $this->getJson(route('api.v1.agency-cars.index', $filter))
                ->assertOk()
                ->assertJsonPath('meta.total', 1)
                ->assertJsonPath('data.0.id', $linked->id);
        }

        $unassigned = $this->getJson(route('api.v1.agency-cars.index', ['assigned' => 0]))->assertOk()->json('data.*.id');
        $this->assertContains($free->id, $unassigned);
        $this->assertNotContains($linked->id, $unassigned);
    }

    public function test_deleting_an_agency_or_car_removes_only_the_link(): void
    {
        $car = Car::factory()->create();
        $agencies = Agency::factory()->count(2)->create();
        $agencies->each(fn (Agency $agency) => $agency->cars()->attach($car, ['quantity' => 1]));

        $this->actingAs($this->admin, 'employee')
            ->deleteJson(route('api.v1.agencies.destroy', $agencies[0]))->assertOk();
        $this->assertModelExists($car);
        $this->assertDatabaseCount('agency_car', 1);

        $car->delete();
        $this->assertModelExists($agencies[1]);
        $this->assertDatabaseCount('agency_car', 0);
    }
}
