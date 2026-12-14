<?php

namespace Tests\Feature;

use App\Models\AttendanceLog;
use App\Models\Employee;
use App\Models\Payroll;
use App\Models\User;
use App\Services\PayrollService;
use App\Services\StatutoryStamp;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DailyContributionBasisTest extends TestCase
{
    use RefreshDatabase;

    public function test_generate_uses_ordinary_earnings_not_undeclared_salary(): void
    {
        $dailyRate = 1000.0;
        $undeclared = 80000.0;
        $employee = Employee::create([
            'employee_id' => 'EMP-BASIS-1',
            'first_name' => 'Daily',
            'last_name' => 'Basis',
            'email' => 'daily-basis@example.com',
            'position' => 'Tester',
            'hire_date' => '2026-01-01',
            'salary' => $dailyRate,
            'undeclared_salary' => $undeclared,
            'rate_type' => 'daily',
            'earnings_based_contributions' => true,
            'status' => 'active',
        ]);

        AttendanceLog::create([
            'employee_id' => $employee->id,
            'date' => '2026-01-05',
            'clock_in_time' => '09:00:00',
            'clock_out_time' => '18:00:00',
            'status' => 'completed',
        ]);

        $admin = User::factory()->create(['role' => 'admin']);
        $this->actingAs($admin)->postJson('/api/payroll/generate', [
            'cutoff_start' => '2026-01-05',
            'cutoff_end' => '2026-01-05',
        ])->assertOk();

        $payroll = Payroll::where('employee_id', $employee->id)->sole();
        $stamp = StatutoryStamp::forDaily(1, $dailyRate, 0, 0, 0, 2);

        $this->assertEquals(1, $payroll->days_worked);
        $this->assertTrue($payroll->earnings_based_contributions);
        $this->assertEquals($dailyRate, (float) $payroll->contribution_basis);
        $this->assertEquals($stamp->basisPesos(), (float) $payroll->contribution_basis);
        $this->assertEquals($undeclared, (float) $payroll->undeclared_salary);
        $this->assertShareLine($payroll, StatutoryStamp::SSS_EE_LABEL, $stamp->shares()->sss);
        $this->assertShareLine($payroll, StatutoryStamp::PHILHEALTH_EE_LABEL, $stamp->shares()->philhealth);
        $this->assertShareLine($payroll, StatutoryStamp::PAGIBIG_EE_LABEL, $stamp->shares()->pagibig);
        $this->assertNotEquals(
            round(PayrollService::calculateSSS($undeclared, 2), 2),
            (float) $payroll->deductions[StatutoryStamp::SSS_EE_LABEL]
        );
    }

    public function test_generate_without_earnings_based_uses_undeclared_salary_split_by_periods(): void
    {
        $this->seed(\Database\Seeders\SystemSettingsSeeder::class);

        $dailyRate = 1000.0;
        $undeclared = 80000.0;
        $employee = Employee::create([
            'employee_id' => 'EMP-BASIS-LEGACY',
            'first_name' => 'Legacy',
            'last_name' => 'Benefits',
            'email' => 'legacy-benefits@example.com',
            'position' => 'Tester',
            'hire_date' => '2026-01-01',
            'salary' => $dailyRate,
            'undeclared_salary' => $undeclared,
            'rate_type' => 'daily',
            'earnings_based_contributions' => false,
            'status' => 'active',
        ]);

        AttendanceLog::create([
            'employee_id' => $employee->id,
            'date' => '2026-01-05',
            'clock_in_time' => '09:00:00',
            'clock_out_time' => '18:00:00',
            'status' => 'completed',
        ]);

        $admin = User::factory()->create(['role' => 'admin']);
        $this->actingAs($admin)->postJson('/api/payroll/generate', [
            'cutoff_start' => '2026-01-05',
            'cutoff_end' => '2026-01-05',
        ])->assertOk();

        $payroll = Payroll::where('employee_id', $employee->id)->sole();
        $stamp = StatutoryStamp::forDailyBenefits($undeclared, 2);

        $this->assertFalse($payroll->earnings_based_contributions);
        $this->assertEquals($undeclared, (float) $payroll->contribution_basis);
        $this->assertEquals($stamp->basisPesos(), (float) $payroll->contribution_basis);
        $this->assertShareLine($payroll, StatutoryStamp::SSS_EE_LABEL, $stamp->shares()->sss);
        $this->assertShareLine($payroll, StatutoryStamp::PHILHEALTH_EE_LABEL, $stamp->shares()->philhealth);
        $this->assertShareLine($payroll, StatutoryStamp::PAGIBIG_EE_LABEL, $stamp->shares()->pagibig);
        $this->assertNotEquals(
            round(PayrollService::calculateSSS($dailyRate, 1), 2),
            (float) $payroll->deductions[StatutoryStamp::SSS_EE_LABEL]
        );
    }

    public function test_generate_with_no_credited_work_stores_a_zero_basis_and_omits_shares(): void
    {
        $employee = Employee::create([
            'employee_id' => 'EMP-BASIS-0',
            'first_name' => 'Idle',
            'last_name' => 'Basis',
            'email' => 'idle-basis@example.com',
            'position' => 'Tester',
            'hire_date' => '2026-01-01',
            'salary' => 1000,
            'undeclared_salary' => 80000,
            'rate_type' => 'daily',
            'earnings_based_contributions' => true,
            'status' => 'active',
        ]);

        $admin = User::factory()->create(['role' => 'admin']);
        $this->actingAs($admin)->postJson('/api/payroll/generate', [
            'cutoff_start' => '2026-01-05',
            'cutoff_end' => '2026-01-05',
        ])->assertOk();

        $payroll = Payroll::where('employee_id', $employee->id)->sole();
        $deductions = $payroll->deductions ?? [];

        $this->assertEquals(0, $payroll->days_worked);
        $this->assertTrue($payroll->earnings_based_contributions);
        $this->assertEquals(0.0, (float) $payroll->contribution_basis);
        $this->assertArrayNotHasKey(StatutoryStamp::SSS_EE_LABEL, $deductions);
        $this->assertArrayNotHasKey(StatutoryStamp::PHILHEALTH_EE_LABEL, $deductions);
        $this->assertArrayNotHasKey(StatutoryStamp::PAGIBIG_EE_LABEL, $deductions);
    }

    public function test_daily_absent_day_is_unpaid_without_an_absent_deduction(): void
    {
        $employee = Employee::create([
            'employee_id' => 'EMP-BASIS-ABS',
            'first_name' => 'Pelecife',
            'last_name' => 'Macay',
            'email' => 'pelecife-macay@example.com',
            'position' => 'Tester',
            'hire_date' => '2026-01-01',
            'salary' => 1000,
            'rate_type' => 'daily',
            'earnings_based_contributions' => true,
            'status' => 'active',
        ]);

        AttendanceLog::create([
            'employee_id' => $employee->id,
            'date' => '2026-01-05',
            'clock_in_time' => '09:00:00',
            'clock_out_time' => '18:00:00',
            'status' => 'completed',
        ]);
        AttendanceLog::create([
            'employee_id' => $employee->id,
            'date' => '2026-01-06',
            'status' => 'absent',
        ]);

        $admin = User::factory()->create(['role' => 'admin']);
        $this->actingAs($admin)->postJson('/api/payroll/generate', [
            'cutoff_start' => '2026-01-05',
            'cutoff_end' => '2026-01-06',
        ])->assertOk();

        $payroll = Payroll::where('employee_id', $employee->id)->sole();
        $deductions = $payroll->deductions ?? [];

        $this->assertEquals(1, $payroll->days_worked);
        $this->assertEquals(1000.00, (float) $payroll->gross_pay);
        $this->assertArrayNotHasKey('Absent', $deductions);
    }

    public function test_first_half_daily_philhealth_is_the_250_floor(): void
    {
        $this->seed(\Database\Seeders\SystemSettingsSeeder::class);

        $employee = Employee::create([
            'employee_id' => 'EMP-PH-1',
            'first_name' => 'First',
            'last_name' => 'Half',
            'email' => 'first-half@example.com',
            'position' => 'Tester',
            'hire_date' => '2026-01-01',
            'salary' => 800,
            'rate_type' => 'daily',
            'earnings_based_contributions' => true,
            'status' => 'active',
        ]);

        AttendanceLog::create([
            'employee_id' => $employee->id,
            'date' => '2026-09-28',
            'clock_in_time' => '08:00:00',
            'clock_out_time' => '17:00:00',
            'status' => 'completed',
        ]);

        $admin = User::factory()->create(['role' => 'admin']);
        $this->actingAs($admin)->postJson('/api/payroll/generate', [
            'cutoff_start' => '2026-09-26',
            'cutoff_end' => '2026-10-10',
        ])->assertOk();

        $payroll = Payroll::where('employee_id', $employee->id)->sole();
        $this->assertEquals(800.0, (float) $payroll->contribution_basis);
        $this->assertEquals(250.0, (float) $payroll->deductions[StatutoryStamp::PHILHEALTH_EE_LABEL]);
        $this->assertEquals(
            round(PayrollService::calculateSSS(800, 1), 2),
            (float) $payroll->deductions[StatutoryStamp::SSS_EE_LABEL]
        );
    }

    public function test_latter_half_true_ups_philhealth_against_first_half_floor(): void
    {
        $this->seed(\Database\Seeders\SystemSettingsSeeder::class);

        $employee = Employee::create([
            'employee_id' => 'EMP-PH-2',
            'first_name' => 'Latter',
            'last_name' => 'Half',
            'email' => 'latter-half@example.com',
            'position' => 'Tester',
            'hire_date' => '2026-01-01',
            'salary' => 800,
            'rate_type' => 'daily',
            'earnings_based_contributions' => true,
            'status' => 'active',
        ]);

        $first = Payroll::create([
            'employee_id' => $employee->id,
            'cutoff_start' => '2026-09-26',
            'cutoff_end' => '2026-10-10',
            'base_salary' => 800,
            'gross_pay' => 8800,
            'net_pay' => 8000,
            'status' => 'draft',
            'deductions' => [
                StatutoryStamp::PHILHEALTH_EE_LABEL => 250,
            ],
        ]);
        $first->forceFill(['contribution_basis' => 8800])->save();

        AttendanceLog::create([
            'employee_id' => $employee->id,
            'date' => '2026-10-12',
            'clock_in_time' => '08:00:00',
            'clock_out_time' => '17:00:00',
            'status' => 'completed',
        ]);

        $admin = User::factory()->create(['role' => 'admin']);
        $this->actingAs($admin)->postJson('/api/payroll/generate', [
            'cutoff_start' => '2026-10-11',
            'cutoff_end' => '2026-10-25',
        ])->assertOk();

        $payroll = Payroll::where('employee_id', $employee->id)
            ->whereDate('cutoff_start', '2026-10-11')
            ->sole();
        $deductions = $payroll->deductions ?? [];

        // Combined ordinary 8800 + 800 = 9600 stays under the PhilHealth floor.
        $this->assertEquals(800.0, (float) $payroll->contribution_basis);
        $this->assertArrayNotHasKey(StatutoryStamp::PHILHEALTH_EE_LABEL, $deductions);
    }

    public function test_latter_half_charges_philhealth_remainder_above_the_floor(): void
    {
        $this->seed(\Database\Seeders\SystemSettingsSeeder::class);

        $employee = Employee::create([
            'employee_id' => 'EMP-PH-3',
            'first_name' => 'Above',
            'last_name' => 'Floor',
            'email' => 'above-floor@example.com',
            'position' => 'Tester',
            'hire_date' => '2026-01-01',
            'salary' => 1000,
            'rate_type' => 'daily',
            'earnings_based_contributions' => true,
            'status' => 'active',
        ]);

        $first = Payroll::create([
            'employee_id' => $employee->id,
            'cutoff_start' => '2026-09-26',
            'cutoff_end' => '2026-10-10',
            'base_salary' => 1000,
            'gross_pay' => 5000,
            'net_pay' => 4500,
            'status' => 'draft',
            'deductions' => [
                StatutoryStamp::PHILHEALTH_EE_LABEL => 250,
            ],
        ]);
        $first->forceFill(['contribution_basis' => 5000])->save();

        // 6 completed days → this ordinary 6000; month ordinary 11000 → EE = 11000*0.05*0.5 = 275.
        foreach (['2026-10-12', '2026-10-13', '2026-10-14', '2026-10-15', '2026-10-16', '2026-10-17'] as $date) {
            AttendanceLog::create([
                'employee_id' => $employee->id,
                'date' => $date,
                'clock_in_time' => '08:00:00',
                'clock_out_time' => '17:00:00',
                'status' => 'completed',
            ]);
        }

        $admin = User::factory()->create(['role' => 'admin']);
        $this->actingAs($admin)->postJson('/api/payroll/generate', [
            'cutoff_start' => '2026-10-11',
            'cutoff_end' => '2026-10-25',
        ])->assertOk();

        $payroll = Payroll::where('employee_id', $employee->id)
            ->whereDate('cutoff_start', '2026-10-11')
            ->sole();

        $this->assertEquals(6000.0, (float) $payroll->contribution_basis);
        $this->assertEquals(25.0, (float) $payroll->deductions[StatutoryStamp::PHILHEALTH_EE_LABEL]);
    }

    public function test_latter_half_without_sibling_charges_full_month_philhealth(): void
    {
        $this->seed(\Database\Seeders\SystemSettingsSeeder::class);

        $employee = Employee::create([
            'employee_id' => 'EMP-PH-4',
            'first_name' => 'No',
            'last_name' => 'Sibling',
            'email' => 'no-sibling@example.com',
            'position' => 'Tester',
            'hire_date' => '2026-01-01',
            'salary' => 800,
            'rate_type' => 'daily',
            'earnings_based_contributions' => true,
            'status' => 'active',
        ]);

        AttendanceLog::create([
            'employee_id' => $employee->id,
            'date' => '2026-10-12',
            'clock_in_time' => '08:00:00',
            'clock_out_time' => '17:00:00',
            'status' => 'completed',
        ]);

        $admin = User::factory()->create(['role' => 'admin']);
        $this->actingAs($admin)->postJson('/api/payroll/generate', [
            'cutoff_start' => '2026-10-11',
            'cutoff_end' => '2026-10-25',
        ])->assertOk();

        $payroll = Payroll::where('employee_id', $employee->id)->sole();
        $this->assertEquals(800.0, (float) $payroll->contribution_basis);
        $this->assertEquals(250.0, (float) $payroll->deductions[StatutoryStamp::PHILHEALTH_EE_LABEL]);
    }

    public function test_monthly_employee_philhealth_still_splits_across_cutoffs(): void
    {
        $this->seed(\Database\Seeders\SystemSettingsSeeder::class);

        $employee = Employee::create([
            'employee_id' => 'EMP-PH-M',
            'first_name' => 'Monthly',
            'last_name' => 'Salary',
            'email' => 'monthly-salary@example.com',
            'position' => 'Tester',
            'hire_date' => '2026-01-01',
            'salary' => 20000,
            'rate_type' => 'monthly',
            'status' => 'active',
        ]);

        $admin = User::factory()->create(['role' => 'admin']);
        $this->actingAs($admin)->postJson('/api/payroll/generate', [
            'cutoff_start' => '2026-10-11',
            'cutoff_end' => '2026-10-25',
        ])->assertOk();

        $payroll = Payroll::where('employee_id', $employee->id)->sole();
        $expected = PayrollService::calculatePhilHealth(20000, 2);
        $this->assertEquals(round($expected, 2), (float) $payroll->deductions[StatutoryStamp::PHILHEALTH_EE_LABEL]);
        $this->assertEquals(20000.0, (float) $payroll->contribution_basis);
    }

    public function test_patch_update_can_edit_share_amounts_but_not_contribution_basis(): void
    {
        $employee = Employee::create([
            'employee_id' => 'EMP-BASIS-LOCK',
            'first_name' => 'Locked',
            'last_name' => 'Shares',
            'email' => 'locked-shares@example.com',
            'position' => 'Tester',
            'hire_date' => '2026-01-01',
            'salary' => 1000,
            'rate_type' => 'daily',
            'status' => 'active',
        ]);

        $payroll = Payroll::create([
            'employee_id' => $employee->id,
            'cutoff_start' => '2026-01-01',
            'cutoff_end' => '2026-01-15',
            'base_salary' => 1000,
            'gross_pay' => 1000,
            'net_pay' => 805,
            'status' => 'draft',
            'deductions' => [
                StatutoryStamp::SSS_EE_LABEL => 50,
                StatutoryStamp::PHILHEALTH_EE_LABEL => 125,
                StatutoryStamp::PAGIBIG_EE_LABEL => 20,
                'Late' => 10,
            ],
        ]);
        $payroll->forceFill(['contribution_basis' => 2000])->save();

        $admin = User::factory()->create(['role' => 'admin']);
        $this->actingAs($admin)->patchJson("/api/payroll/{$payroll->id}", [
            'contribution_basis' => 99999,
            'deductions' => [
                ['label' => StatutoryStamp::SSS_EE_LABEL, 'amount' => 1],
                ['label' => StatutoryStamp::PHILHEALTH_EE_LABEL, 'amount' => 2],
                ['label' => StatutoryStamp::PAGIBIG_EE_LABEL, 'amount' => 3],
                ['label' => 'Late', 'amount' => 40],
            ],
        ])->assertOk();

        $payroll->refresh();

        // contribution_basis is not fillable — generate-time stamp stays put.
        $this->assertEquals(2000.0, (float) $payroll->contribution_basis);
        $this->assertEquals(1.0, (float) $payroll->deductions[StatutoryStamp::SSS_EE_LABEL]);
        $this->assertEquals(2.0, (float) $payroll->deductions[StatutoryStamp::PHILHEALTH_EE_LABEL]);
        $this->assertEquals(3.0, (float) $payroll->deductions[StatutoryStamp::PAGIBIG_EE_LABEL]);
        $this->assertEquals(40.0, (float) $payroll->deductions['Late']);
    }

    private function assertShareLine(Payroll $payroll, string $label, float $amount): void
    {
        $this->assertEquals(round($amount, 2), (float) $payroll->deductions[$label]);
    }
}
