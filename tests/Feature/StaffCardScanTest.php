<?php

namespace Tests\Feature;

use App\Exports\ArrayExport;
use App\Models\Config\Department;
use App\Models\SelfService\Employee;
use App\Models\SelfService\Rank;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Maatwebsite\Excel\Facades\Excel;
use Tests\Concerns\SetsUpAccess;
use Tests\TestCase;

/** The page a staff ID card's QR code opens: by the card code only, saying whether they still work here. */
class StaffCardScanTest extends TestCase
{
    use RefreshDatabase, SetsUpAccess;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake(); // adding an employee queues an SRMS push
    }

    private function employee(): Employee
    {
        return Employee::create([
            'staff_id' => '755001', 'first_name' => 'Kofi', 'last_name' => 'Mensah', 'title' => 'Dr.', 'rank_id' => Rank::create(['name' => 'Senior Lecturer'])->id,
            'department_id' => Department::create(['name' => 'ICT'])->id,
        ])->fresh();
    }

    public function test_every_new_staff_member_gets_a_card_code_apart_from_their_record_id_and_never_sent_with_it(): void
    {
        $employee = $this->employee();

        $this->assertTrue(Str::isUuid($employee->card_token));
        $this->assertNotSame($employee->uuid, $employee->card_token);
        $this->assertArrayNotHasKey('card_token', $employee->toArray());
    }

    public function test_shows_current_staff_with_their_department_and_job_title(): void
    {
        $employee = $this->employee();

        $this->get('/api/scan/'.strtoupper($employee->card_token))->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertSeeInOrder(['Current staff', 'Dr. Kofi Mensah', 'Staff ID 755001', 'ICT', 'Senior Lecturer'])
            ->assertSee('Compare the photo with the person holding the card.');
    }

    public function test_says_when_someone_no_longer_works_here(): void
    {
        $employee = $this->employee();
        $employee->update(['termination_date' => now()->subDay()->toDateString()]);
        $this->get("/api/scan/{$employee->card_token}")->assertOk()->assertSee('No longer works here')->assertDontSee('Senior Lecturer');

        $archived = Employee::create(['staff_id' => '755002', 'first_name' => 'Ama', 'last_name' => 'Owusu', 'department_id' => $employee->department_id]);
        $archived->delete();
        $this->get("/api/scan/{$archived->card_token}")->assertOk()->assertSee('No longer works here');
    }

    public function test_the_record_id_and_unknown_codes_are_not_recognised(): void
    {
        $employee = $this->employee();

        $this->get("/api/scan/{$employee->uuid}")->assertNotFound()->assertSee('Card not recognised');
        $this->get('/api/scan/nope')->assertNotFound()->assertSee('Card not recognised');
    }

    public function test_only_super_admins_and_people_given_it_download_the_id_card_list_of_current_staff(): void
    {
        $this->setUpAccess([]);
        $employee = $this->employee();
        $left = Employee::create(['staff_id' => '755003', 'first_name' => 'Yaw', 'last_name' => 'Boateng', 'department_id' => $employee->department_id,
            'termination_date' => now()->subMonth()->toDateString()]);

        Sanctum::actingAs($this->userWithRole('hr'));
        $this->get('/api/v1/employees/id-cards')->assertForbidden();

        Excel::fake();
        $officer = $this->userWithRole('staff');
        $officer->givePermissionTo('export-id-cards');
        Sanctum::actingAs($officer);
        $this->get('/api/v1/employees/id-cards?search=755')->assertOk();
        Excel::assertDownloaded('staff-id-cards.xlsx', function (ArrayExport $export) use ($employee, $left) {
            $rows = collect($export->array());

            return $export->headings() === ['First name', 'Last name', 'Other names', 'Rank', 'Position', 'Department', 'Staff ID', 'Card token', 'Scan link']
                && $rows->contains(fn (array $row) => $row[0] === 'Kofi' && $row[3] === 'Senior Lecturer' && $row[5] === 'ICT'
                    && $row[6] === '755001' && $row[7] === $employee->card_token
                    && $row[8] === url("/api/scan/{$employee->card_token}"))
                && ! $rows->contains(fn (array $row) => $row[6] === $left->staff_id);
        });
        $this->assertDatabaseHas('activity_log', ['description' => 'Downloaded the staff ID card list', 'causer_id' => $officer->id]);

        // Someone added without a card code (outside the model) gets one, so the link can be built.
        DB::table('employees')->where('id', $employee->id)->update(['card_token' => null]);
        Sanctum::actingAs($this->userWithRole('super-admin'));
        $this->get('/api/v1/employees/id-cards')->assertOk();
        $this->assertTrue(Str::isUuid($employee->fresh()->card_token));
    }

    public function test_every_staff_member_without_a_card_code_gets_one_past_the_first_thousand(): void
    {
        $department = Department::create(['name' => 'ICT'])->id;
        $now = now();
        DB::table('employees')->insert(collect(range(1, 1054))->map(fn (int $i) => [
            'uuid' => (string) Str::uuid(), 'staff_id' => "S{$i}", 'first_name' => 'Staff', 'last_name' => "No {$i}",
            'department_id' => $department, 'created_at' => $now, 'updated_at' => $now,
        ])->all());
        $kept = Employee::first()->card_token ?? null;

        (require database_path('migrations/2026_12_02_100200_fill_missing_employee_card_tokens.php'))->up();

        $this->assertSame(0, DB::table('employees')->whereNull('card_token')->count());
        $this->assertSame(DB::table('employees')->count(), DB::table('employees')->distinct()->count('card_token'));
    }
}
