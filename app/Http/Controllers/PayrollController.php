<?php

namespace App\Http\Controllers;

use App\Models\{
    PayrollPeriod,
    PayrollRecord,
    PayrollDeduction,
    PayrollAllowance,
    Employee,
    Loan,
    ThirteenthMonth,
    ThirteenthMonthPeriod,
    Attendance,
    Holiday,
    Leave,
    OvertimeRequest,
};
use Illuminate\Http\Request;
use Illuminate\Support\Facades\{DB, Log};
use Carbon\Carbon;
use Carbon\CarbonPeriod;
use Exception;
use Throwable;
use Illuminate\Validation\Rule;
use Illuminate\Support\Facades\Validator;


use function PHPUnit\Framework\isNull;

class PayrollController extends Controller
{

    /**
     * Create a new payroll period and generate records for selected employees
     */




    public function createPayrollPeriod(Request $request)
    {
        $validated = $request->validate([
            'period_name' => 'required|string|max:255',
            'pay_date' => 'required|date',
            'cutoff_start_date' => 'required|date',
            'cutoff_end_date' => 'required|date|after_or_equal:cutoff_start_date',
            'employees' => 'required|array|min:1',
            'employees.*.employee_id' => 'required|integer|exists:employees,id',
            'employees.*.remarks' => 'nullable|string',
            'employees.*.days_worked' => 'nullable|numeric|min:0',
            'employees.*.absences' => 'nullable|numeric|min:0',
            'employees.*.overtime_hours' => 'nullable|numeric|min:0',
        ]);

        DB::beginTransaction();

        try {
            // CUTOFF DATES
            $cutoffStart = Carbon::parse($validated['cutoff_start_date'])->startOfDay();
            $cutoffEnd = Carbon::parse($validated['cutoff_end_date'])->endOfDay();

            // CREATE PAYROLL PERIOD
            $payrollPeriod = PayrollPeriod::create([
                'period_name' => $validated['period_name'],
                'pay_date' => $validated['pay_date'],
                'cutoff_start_date' => $validated['cutoff_start_date'],
                'cutoff_end_date' => $validated['cutoff_end_date'],
                'status' => 'draft',
            ]);

            // GET HOLIDAYS WITHIN CUTOFF
            $holidays = Holiday::with('holidayType')
                ->whereBetween('holiday_date', [
                    $cutoffStart->toDateString(),
                    $cutoffEnd->toDateString(),
                ])
                ->where('is_archived', 0)
                ->get()
                ->keyBy(function ($holiday) {
                    return Carbon::parse($holiday->holiday_date)->toDateString();
                });

            // CALCULATE TOTAL WORKING DAYS
            $cutoffDays = 0;

            $cutoffPeriod = CarbonPeriod::create(
                $cutoffStart->copy()->startOfDay(),
                $cutoffEnd->copy()->startOfDay()
            );

            foreach ($cutoffPeriod as $date) {
                if ($date->isWeekend()) {
                    continue;
                }

                $dateString = $date->toDateString();

                if ($holidays->has($dateString)) {
                    continue;
                }

                $cutoffDays++;
            }

            // LOOP THROUGH SELECTED EMPLOYEES
            foreach ($validated['employees'] as $employeeInput) {

                // GET EMPLOYEE
                $employee = Employee::where('id', $employeeInput['employee_id'])
                    ->where('is_active', 1)
                    ->where('is_archived', 0)
                    ->first();

                if (!$employee) {
                    throw new Exception(
                        'Employee with ID ' . $employeeInput['employee_id'] .
                            ' was not found or is inactive.'
                    );
                }

                // OVERTIME
                $approvedOvertimeHours = OvertimeRequest::where(
                    'employee_id',
                    $employee->id
                )
                    ->where('is_archived', 0)
                    ->where('status', 'Approved')
                    ->whereBetween('overtime_date', [
                        $cutoffStart->toDateString(),
                        $cutoffEnd->toDateString(),
                    ])
                    ->sum('total_hours');

                // MANUAL OVERTIME OVERRIDE
                $hasManualOvertime =
                    array_key_exists('overtime_hours', $employeeInput)
                    && $employeeInput['overtime_hours'] !== null;

                if ($hasManualOvertime) {
                    $overtime = (float) $employeeInput['overtime_hours'];
                } else {
                    $overtime = (float) $approvedOvertimeHours;
                }

                // DAILY / HOURLY RATE
                $daily = (float) $employee->base_salary;
                $hourlyRate = $daily / 8;

                // GET ATTENDANCE RECORDS
                $attendanceRecords = Attendance::where(
                    'employee_id',
                    $employee->id
                )
                    ->whereIn('status', [
                        'Present',
                        'Late',
                    ])
                    ->where(function ($query) use ($cutoffStart, $cutoffEnd) {
                        $query->whereBetween(
                            DB::raw('DATE(clock_in)'),
                            [
                                $cutoffStart->toDateString(),
                                $cutoffEnd->toDateString(),
                            ]
                        )
                            ->orWhereBetween(
                                DB::raw('DATE(clock_out)'),
                                [
                                    $cutoffStart->toDateString(),
                                    $cutoffEnd->toDateString(),
                                ]
                            );
                    })
                    ->get()
                    ->unique('id')
                    ->values();

                // BUILD ATTENDANCE DATES
                $attendanceDates = collect();

                foreach ($attendanceRecords as $attendance) {

                    $attendanceDateValue =
                        $attendance->clock_in ?? $attendance->clock_out;

                    if (!$attendanceDateValue) {
                        continue;
                    }

                    $attendanceDate = Carbon::parse($attendanceDateValue)->startOfDay();

                    if ($attendanceDate->lt($cutoffStart->copy()->startOfDay())) {
                        continue;
                    }

                    if ($attendanceDate->gt($cutoffEnd->copy()->startOfDay())) {
                        continue;
                    }

                    if ($attendanceDate->isWeekend()) {
                        continue;
                    }

                    $attendanceDates->push($attendanceDate->toDateString());
                }

                $attendanceDates = $attendanceDates
                    ->unique()
                    ->values();

                // GET APPROVED LEAVES
                $approvedLeaves = DB::table('leaves')
                    ->where('employee_id', $employee->id)
                    ->where('status', 'Approved')
                    ->where('is_archived', 0)
                    ->where(function ($query) use ($cutoffStart, $cutoffEnd) {
                        $query->whereBetween(
                            'start_date',
                            [
                                $cutoffStart->toDateString(),
                                $cutoffEnd->toDateString(),
                            ]
                        )
                            ->orWhereBetween(
                                'end_date',
                                [
                                    $cutoffStart->toDateString(),
                                    $cutoffEnd->toDateString(),
                                ]
                            )
                            ->orWhere(function ($q) use ($cutoffStart, $cutoffEnd) {
                                $q->where(
                                    'start_date',
                                    '<=',
                                    $cutoffStart->toDateString()
                                )
                                    ->where(
                                        'end_date',
                                        '>=',
                                        $cutoffEnd->toDateString()
                                    );
                            });
                    })
                    ->get();

                // BUILD PAID LEAVE DATES
                $paidLeaveDates = collect();

                foreach ($approvedLeaves as $leave) {

                    $leaveStart = Carbon::parse($leave->start_date)->startOfDay();
                    $leaveEnd = Carbon::parse($leave->end_date)->startOfDay();

                    if ($leaveStart->lt($cutoffStart->copy()->startOfDay())) {
                        $leaveStart = $cutoffStart->copy()->startOfDay();
                    }

                    if ($leaveEnd->gt($cutoffEnd->copy()->startOfDay())) {
                        $leaveEnd = $cutoffEnd->copy()->startOfDay();
                    }

                    if ($leaveStart->gt($leaveEnd)) {
                        continue;
                    }

                    $leavePeriod = CarbonPeriod::create(
                        $leaveStart,
                        $leaveEnd
                    );

                    foreach ($leavePeriod as $leaveDate) {

                        if ($leaveDate->isWeekend()) {
                            continue;
                        }

                        $dateString = $leaveDate->toDateString();

                        // Do not count a leave date if the employee has attendance
                        if ($attendanceDates->contains($dateString)) {
                            continue;
                        }

                        $paidLeaveDates->push($dateString);
                    }
                }

                $paidLeaveDates = $paidLeaveDates
                    ->unique()
                    ->values();

                // PROCESS ATTENDANCE PAY
                $normalPay = 0;
                $holidayPay = 0;
                $actualNormalWorkedDays = 0;
                $phHolidayWorkedDays = 0;
                $usHolidayPresentDays = 0;

                foreach ($attendanceRecords as $attendance) {

                    $attendanceDateValue =
                        $attendance->clock_in ?? $attendance->clock_out;

                    if (!$attendanceDateValue) {
                        continue;
                    }

                    $attendanceDate = Carbon::parse($attendanceDateValue)->startOfDay();
                    $dateString = $attendanceDate->toDateString();

                    if ($attendanceDate->lt($cutoffStart->copy()->startOfDay())) {
                        continue;
                    }

                    if ($attendanceDate->gt($cutoffEnd->copy()->startOfDay())) {
                        continue;
                    }

                    if ($attendanceDate->isWeekend()) {
                        continue;
                    }

                    if ($holidays->has($dateString)) {

                        $holiday = $holidays->get($dateString);

                        // US HOLIDAY: PRESENT BUT UNPAID
                        if (
                            $holiday->holidayType &&
                            strtoupper($holiday->holidayType->country ?? '') === 'US'
                        ) {
                            $usHolidayPresentDays++;
                            continue;
                        }

                        // PH HOLIDAY PAY
                        $holidayRate = $holiday->holidayType->rate ?? 1;

                        $holidayPay += $daily * $holidayRate;
                        $phHolidayWorkedDays++;

                        continue;
                    }

                    // NORMAL WORKDAY
                    $normalPay += $daily;
                    $actualNormalWorkedDays++;
                }

                // PAID LEAVE DAYS
                $paidLeaveDays = $paidLeaveDates->count();

                // PAID LEAVE PAY
                $paidLeavePay = $daily * $paidLeaveDays;

                // AUTOMATIC DAYS WORKED
                // Approved leave is NOT included in days_worked.
                $automaticDaysWorked =
                    $actualNormalWorkedDays
                    + $phHolidayWorkedDays;

                // AUTOMATIC ABSENCES
                // Approved leave does NOT count as an absence.
                $automaticAbsences = max(
                    $cutoffDays
                        - $actualNormalWorkedDays
                        - $paidLeaveDays
                        - $phHolidayWorkedDays,
                    0
                );

                // MANUAL DAYS WORKED / ABSENCES
                $hasManualDaysWorked =
                    array_key_exists('days_worked', $employeeInput)
                    && $employeeInput['days_worked'] !== null;

                $hasManualAbsences =
                    array_key_exists('absences', $employeeInput)
                    && $employeeInput['absences'] !== null;

                // FINAL DAYS WORKED
                if ($hasManualDaysWorked) {
                    $paidDays = (float) $employeeInput['days_worked'];
                } else {
                    $paidDays = $automaticDaysWorked;
                }

                // FINAL ABSENCES
                if ($hasManualAbsences) {
                    $absences = (float) $employeeInput['absences'];
                } else {
                    $absences = $automaticAbsences;
                }

                // PRESENT DAYS
                // Worked days + approved leave days + US holiday attendance.
                $presentDays =
                    $paidDays
                    + $paidLeaveDays
                    + $usHolidayPresentDays;

                // MANUAL DAYS WORKED PAY ADJUSTMENT
                if ($hasManualDaysWorked) {
                    $normalPay = $daily * $paidDays;
                }

                // NIGHT DIFFERENTIAL
                $nightHours = $employee->night_hours ?? 0;
                $nightRate = $employee->night_rate ?? 10;

                $nightDiffPerDay =
                    $hourlyRate
                    * ($nightRate / 100)
                    * $nightHours;

                $nightDiffDays = $hasManualDaysWorked
                    ? $paidDays
                    : $actualNormalWorkedDays;

                $totalNightDiff =
                    $hourlyRate
                    * ($nightRate / 100)
                    * $nightHours
                    * $nightDiffDays;

                // OVERTIME
                $overtimePay = $overtime * ($hourlyRate * 1.25);

                // GROSS BASE
                $grossBase =
                    $normalPay
                    + $holidayPay
                    + $overtimePay;

                // CHECK LATE ATTENDANCE
                // Checks both status and is_late from the attendance table.
                $hasLate = Attendance::where(
                    'employee_id',
                    $employee->id
                )
                    ->where(function ($query) {
                        $query->where('status', 'Late')
                            ->orWhere('is_late', 1);
                    })
                    ->where(function ($query) use ($cutoffStart, $cutoffEnd) {
                        $query->whereBetween(
                            DB::raw('DATE(clock_in)'),
                            [
                                $cutoffStart->toDateString(),
                                $cutoffEnd->toDateString(),
                            ]
                        )
                            ->orWhereBetween(
                                DB::raw('DATE(clock_out)'),
                                [
                                    $cutoffStart->toDateString(),
                                    $cutoffEnd->toDateString(),
                                ]
                            );
                    })
                    ->exists();

                // PERFECT ATTENDANCE DEBUG
                $payDate = Carbon::parse($validated['pay_date']);

                Log::info('========== PAYROLL PERFECT ATTENDANCE DEBUG ==========', [
                    'employee_id' => $employee->id,
                    'payroll_period_id' => $payrollPeriod->id,
                    'pay_date' => $validated['pay_date'],
                    'pay_date_day' => $payDate->day,
                    'days_worked' => $paidDays,
                    'present_days' => $presentDays,
                    'paid_leave_days' => $paidLeaveDays,
                    'absences' => $absences,
                    'has_late' => $hasLate,
                    'cutoff_start' => $cutoffStart->toDateString(),
                    'cutoff_end' => $cutoffEnd->toDateString(),
                ]);

                // GET EMPLOYEE ALLOWANCES
                $allowances = DB::table('employee_allowance')
                    ->join(
                        'allowance_types',
                        'employee_allowance.allowance_type_id',
                        '=',
                        'allowance_types.id'
                    )
                    ->where(
                        'employee_allowance.employee_id',
                        $employee->id
                    )
                    ->where('allowance_types.is_archived', 0)
                    ->select(
                        'allowance_types.id as allowance_type_id',
                        'allowance_types.type_name',
                        'employee_allowance.amount'
                    )
                    ->get();

                // DEBUG: RETRIEVED ALLOWANCES
                Log::info('EMPLOYEE ALLOWANCES RETRIEVED', [
                    'employee_id' => $employee->id,
                    'allowances_count' => $allowances->count(),
                    'allowances' => $allowances->toArray(),
                ]);

                // CALCULATE ALLOWANCES
                $totalAllowances = 0;
                $allowanceRecords = [];

                foreach ($allowances as $allowance) {

                    $allowanceAmount = 0;

                    Log::info('PROCESSING PAYROLL ALLOWANCE', [
                        'employee_id' => $employee->id,
                        'allowance_type_id' => $allowance->allowance_type_id,
                        'allowance_name' => $allowance->type_name,
                        'assigned_amount' => $allowance->amount,
                    ]);

                    // PERFECT ATTENDANCE
                    if ((int) $allowance->allowance_type_id === 12) {

                        $isPayDateFifth = $payDate->day === 5;
                        $hasNoAbsences = (float) $absences <= 0;
                        $hasNoLate = !$hasLate;

                        Log::info('PERFECT ATTENDANCE ELIGIBILITY CHECK', [
                            'employee_id' => $employee->id,
                            'pay_date' => $validated['pay_date'],
                            'is_pay_date_fifth' => $isPayDateFifth,
                            'absences' => $absences,
                            'has_no_absences' => $hasNoAbsences,
                            'has_late' => $hasLate,
                            'has_no_late' => $hasNoLate,
                            'assigned_amount' => $allowance->amount,
                        ]);

                        if (
                            $isPayDateFifth &&
                            $hasNoAbsences &&
                            $hasNoLate
                        ) {
                            $allowanceAmount = (float) $allowance->amount;

                            Log::info('PERFECT ATTENDANCE APPROVED', [
                                'employee_id' => $employee->id,
                                'allowance_amount' => $allowanceAmount,
                            ]);
                        } else {

                            $allowanceAmount = 0;

                            $failedConditions = [];

                            if (!$isPayDateFifth) {
                                $failedConditions[] = 'Pay date is not the 5th.';
                            }

                            if (!$hasNoAbsences) {
                                $failedConditions[] = 'Employee has absences.';
                            }

                            if (!$hasNoLate) {
                                $failedConditions[] = 'Employee has Late attendance.';
                            }

                            Log::warning('PERFECT ATTENDANCE REJECTED', [
                                'employee_id' => $employee->id,
                                'failed_conditions' => $failedConditions,
                            ]);
                        }
                    } else {

                        // NORMAL ALLOWANCE: MONTHLY AMOUNT / 2
                        $allowanceAmount = (float) $allowance->amount / 2;
                    }

                    Log::info('PAYROLL ALLOWANCE CALCULATION RESULT', [
                        'employee_id' => $employee->id,
                        'allowance_type_id' => $allowance->allowance_type_id,
                        'allowance_name' => $allowance->type_name,
                        'assigned_amount' => $allowance->amount,
                        'calculated_amount' => $allowanceAmount,
                    ]);

                    if ($allowanceAmount > 0) {

                        $totalAllowances += $allowanceAmount;

                        $allowanceRecords[] = [
                            'allowance_type_id' => $allowance->allowance_type_id,
                            'amount' => $allowanceAmount,
                        ];
                    }
                }

                // FINAL ALLOWANCE SUMMARY
                Log::info('FINAL PAYROLL ALLOWANCE SUMMARY', [
                    'employee_id' => $employee->id,
                    'total_allowances' => $totalAllowances,
                    'allowance_records' => $allowanceRecords,
                ]);

                // GROSS INCLUDING ALLOWANCES
                $grossWithAllowances =
                    $grossBase
                    + $paidLeavePay
                    + $totalAllowances
                    + $totalNightDiff;

                // GET EMPLOYEE BENEFITS
                $benefits = DB::table('employee_benefit')
                    ->join(
                        'benefit_types',
                        'employee_benefit.benefit_type_id',
                        '=',
                        'benefit_types.id'
                    )
                    ->where(
                        'employee_benefit.employee_id',
                        $employee->id
                    )
                    ->where('benefit_types.is_active', 1)
                    ->where('benefit_types.is_archived', 0)
                    ->select(
                        'benefit_types.id as benefit_type_id',
                        'benefit_types.benefit_name',
                        'employee_benefit.amount'
                    )
                    ->get();

                // BENEFIT DEDUCTIONS
                $totalBenefitDeductions = 0;
                $benefitRecords = [];

                foreach ($benefits as $benefit) {

                    $deductionAmount = $benefit->amount / 2;

                    $totalBenefitDeductions += $deductionAmount;

                    $benefitRecords[] = [
                        'benefit_type_id' => $benefit->benefit_type_id,
                        'amount' => $deductionAmount,
                    ];
                }

                // LATE DEDUCTIONS
                $totalLateDeductions = Attendance::where(
                    'employee_id',
                    $employee->id
                )
                    ->whereIn('status', [
                        'Present',
                        'Late',
                    ])
                    ->where(function ($query) use ($cutoffStart, $cutoffEnd) {
                        $query->whereBetween(
                            DB::raw('DATE(clock_in)'),
                            [
                                $cutoffStart->toDateString(),
                                $cutoffEnd->toDateString(),
                            ]
                        )
                            ->orWhereBetween(
                                DB::raw('DATE(clock_out)'),
                                [
                                    $cutoffStart->toDateString(),
                                    $cutoffEnd->toDateString(),
                                ]
                            );
                    })
                    ->sum('late_deduction');

                // GET ACTIVE LOANS
                $loans = Loan::where(
                    'employee_id',
                    $employee->id
                )
                    ->where('is_archived', 0)
                    ->whereIn('status', [
                        'active',
                        'Active',
                    ])
                    ->get();

                // LOAN DEDUCTIONS
                $totalLoanDeductions = 0;
                $loanRecords = [];

                foreach ($loans as $loan) {

                    $loanDeduction = $loan->monthly_amortization / 2;

                    if (
                        isset($loan->remaining_balance) &&
                        $loan->remaining_balance !== null
                    ) {
                        $loanDeduction = min(
                            $loanDeduction,
                            $loan->remaining_balance
                        );
                    }

                    if ($loanDeduction <= 0) {
                        continue;
                    }

                    $totalLoanDeductions += $loanDeduction;

                    $loanRecords[] = [
                        'loan' => $loan,
                        'amount' => $loanDeduction,
                    ];
                }

                // TOTAL DEDUCTIONS
                $totalDeductions =
                    $totalBenefitDeductions
                    + $totalLoanDeductions
                    + $totalLateDeductions;

                // NET PAY
                $netPay =
                    $grossWithAllowances
                    - $totalDeductions;

                // CREATE PAYROLL RECORD
                $payrollRecord = PayrollRecord::create([

                    'payroll_period_id' => $payrollPeriod->id,

                    'employee_id' => $employee->id,

                    'daily_rate' => $daily,

                    'days_worked' => $paidDays,

                    'present_days' => $presentDays,

                    'overtime_hours' => $overtime,

                    'absences' => $absences,

                    'holiday_pay' => $holidayPay,

                    'night_diff_pay' => $totalNightDiff,

                    'gross_base' => $grossBase,

                    'leave_pay' => $paidLeavePay,

                    'gross_pay' => $grossWithAllowances,

                    'total_allowances' => $totalAllowances,

                    'total_loan_deductions' => $totalLoanDeductions,

                    'total_late_deductions' => $totalLateDeductions,

                    'total_deductions' => $totalDeductions,

                    'net_pay' => $netPay,

                    'remarks' => $employeeInput['remarks'] ?? null,

                ]);

                // DEBUG: PAYROLL RECORD CREATED
                Log::info('PAYROLL RECORD CREATED', [
                    'employee_id' => $employee->id,
                    'payroll_record_id' => $payrollRecord->id,
                    'days_worked' => $paidDays,
                    'present_days' => $presentDays,
                    'paid_leave_days' => $paidLeaveDays,
                    'absences' => $absences,
                    'total_allowances' => $totalAllowances,
                    'gross_pay' => $grossWithAllowances,
                    'net_pay' => $netPay,
                ]);

                // SAVE BENEFIT DEDUCTIONS
                foreach ($benefitRecords as $benefitRecord) {

                    PayrollDeduction::create([
                        'payroll_record_id' => $payrollRecord->id,
                        'benefit_type_id' => $benefitRecord['benefit_type_id'],
                        'deduction_amount' => $benefitRecord['amount'],
                    ]);
                }

                // SAVE LOAN DEDUCTIONS + UPDATE BALANCE
                foreach ($loanRecords as $loanRecord) {

                    $loan = $loanRecord['loan'];
                    $deductionAmount = $loanRecord['amount'];

                    PayrollDeduction::create([
                        'payroll_record_id' => $payrollRecord->id,
                        'loan_id' => $loan->id,
                        'deduction_amount' => $deductionAmount,
                    ]);

                    if (
                        isset($loan->remaining_balance) &&
                        $loan->remaining_balance !== null
                    ) {

                        $newBalance =
                            $loan->remaining_balance - $deductionAmount;

                        if ($newBalance <= 0) {
                            $loan->remaining_balance = 0;
                            $loan->status = 'paid';
                        } else {
                            $loan->remaining_balance = $newBalance;
                        }

                        $loan->save();
                    }
                }

                // SAVE ALLOWANCES
                foreach ($allowanceRecords as $allowanceRecord) {

                    $savedAllowance = PayrollAllowance::create([
                        'payroll_record_id' => $payrollRecord->id,
                        'allowance_type_id' => $allowanceRecord['allowance_type_id'],
                        'allowance_amount' => $allowanceRecord['amount'],
                    ]);

                    Log::info('PAYROLL ALLOWANCE SAVED', [
                        'employee_id' => $employee->id,
                        'payroll_record_id' => $payrollRecord->id,
                        'payroll_allowance_id' => $savedAllowance->id,
                        'allowance_type_id' => $savedAllowance->allowance_type_id,
                        'allowance_amount' => $savedAllowance->allowance_amount,
                    ]);
                }

                // VERIFY PERFECT ATTENDANCE IN SAVED RECORDS
                $savedPerfectAttendance = PayrollAllowance::where(
                    'payroll_record_id',
                    $payrollRecord->id
                )
                    ->where('allowance_type_id', 12)
                    ->first();

                Log::info('PERFECT ATTENDANCE SAVE VERIFICATION', [
                    'employee_id' => $employee->id,
                    'payroll_record_id' => $payrollRecord->id,
                    'perfect_attendance_saved' => $savedPerfectAttendance !== null,
                    'saved_amount' => $savedPerfectAttendance->allowance_amount ?? 0,
                ]);
            }

            // COMMIT
            DB::commit();

            // RESPONSE
            return response()->json([
                'isSuccess' => true,
                'message' => 'Payroll period created and processed successfully.',
                'data' => $payrollPeriod,
            ], 201);
        } catch (Exception $e) {

            // ROLLBACK
            DB::rollBack();

            Log::error('PAYROLL PERIOD CREATION FAILED', [
                'message' => $e->getMessage(),
                'file' => $e->getFile(),
                'line' => $e->getLine(),
            ]);

            return response()->json([
                'isSuccess' => false,
                'message' => 'Failed to create payroll period.',
                'error' => $e->getMessage(),
            ], 500);
        }
    }



    // public function createPayrollPeriod(Request $request)
    // {
    //     $validated = $request->validate([
    //         'period_name' => 'required|string|max:255',
    //         'pay_date' => 'required|date',
    //         'cutoff_start_date' => 'required|date',
    //         'cutoff_end_date' => 'required|date|after_or_equal:cutoff_start_date',
    //         'employees' => 'required|array|min:1',
    //         'employees.*.employee_id' => 'required|integer|exists:employees,id',
    //         'employees.*.remarks' => 'nullable|string',
    //         'employees.*.days_worked' => 'nullable|numeric|min:0',
    //         'employees.*.absences' => 'nullable|numeric|min:0',
    //         'employees.*.overtime_hours' => 'nullable|numeric|min:0',
    //     ]);

    //     try {

    //         DB::beginTransaction();

    //         // ========================================
    //         // CUTOFF DATES
    //         // ========================================

    //         $cutoffStart = Carbon::parse(
    //             $validated['cutoff_start_date']
    //         )->startOfDay();

    //         $cutoffEnd = Carbon::parse(
    //             $validated['cutoff_end_date']
    //         )->endOfDay();

    //         // ========================================
    //         // CREATE PAYROLL PERIOD
    //         // ========================================

    //         $payrollPeriod = PayrollPeriod::create([
    //             'period_name' => $validated['period_name'],
    //             'pay_date' => $validated['pay_date'],
    //             'cutoff_start_date' => $validated['cutoff_start_date'],
    //             'cutoff_end_date' => $validated['cutoff_end_date'],
    //             'status' => 'draft',
    //         ]);

    //         // ========================================
    //         // GET HOLIDAYS WITHIN CUTOFF
    //         // ========================================

    //         $holidays = Holiday::with('holidayType')
    //             ->whereBetween('holiday_date', [
    //                 $cutoffStart->toDateString(),
    //                 $cutoffEnd->toDateString(),
    //             ])
    //             ->where('is_archived', 0)
    //             ->get()
    //             ->keyBy(function ($holiday) {
    //                 return Carbon::parse(
    //                     $holiday->holiday_date
    //                 )->toDateString();
    //             });

    //         // ========================================
    //         // CALCULATE TOTAL WORKING DAYS
    //         // ========================================

    //         $cutoffDays = 0;

    //         $cutoffPeriod = CarbonPeriod::create(
    //             $cutoffStart->copy()->startOfDay(),
    //             $cutoffEnd->copy()->startOfDay()
    //         );

    //         foreach ($cutoffPeriod as $date) {

    //             if ($date->isWeekend()) {
    //                 continue;
    //             }

    //             $dateString = $date->toDateString();

    //             if ($holidays->has($dateString)) {
    //                 continue;
    //             }

    //             $cutoffDays++;
    //         }

    //         // ========================================
    //         // LOOP THROUGH SELECTED EMPLOYEES
    //         // ========================================

    //         foreach ($validated['employees'] as $employeeInput) {

    //             // ========================================
    //             // GET EMPLOYEE
    //             // ========================================

    //             $employee = Employee::where(
    //                 'id',
    //                 $employeeInput['employee_id']
    //             )
    //                 ->where('is_active', 1)
    //                 ->where('is_archived', 0)
    //                 ->first();

    //             if (!$employee) {
    //                 throw new Exception(
    //                     'Employee with ID ' .
    //                         $employeeInput['employee_id'] .
    //                         ' was not found or is inactive.'
    //                 );
    //             }

    //             // ========================================
    //             // OVERTIME
    //             // ========================================

    //             $approvedOvertimeHours = OvertimeRequest::where(
    //                 'employee_id',
    //                 $employee->id
    //             )
    //                 ->where('is_archived', 0)
    //                 ->where('status', 'Approved')
    //                 ->whereBetween('overtime_date', [
    //                     $cutoffStart->toDateString(),
    //                     $cutoffEnd->toDateString(),
    //                 ])
    //                 ->sum('total_hours');

    //             // MANUAL OVERTIME OVERRIDE

    //             $hasManualOvertime =
    //                 array_key_exists('overtime_hours', $employeeInput)
    //                 && $employeeInput['overtime_hours'] !== null;

    //             if ($hasManualOvertime) {
    //                 $overtime = (float) $employeeInput['overtime_hours'];
    //             } else {
    //                 $overtime = (float) $approvedOvertimeHours;
    //             }

    //             // ========================================
    //             // DAILY / HOURLY RATE
    //             // ========================================

    //             $daily = (float) $employee->base_salary;

    //             $hourlyRate = $daily / 8;

    //             // ========================================
    //             // GET ATTENDANCE RECORDS
    //             // ========================================

    //             $attendanceRecords = Attendance::where(
    //                 'employee_id',
    //                 $employee->id
    //             )
    //                 ->whereIn('status', [
    //                     'Present',
    //                     'Late',
    //                 ])
    //                 ->where(function ($query) use ($cutoffStart, $cutoffEnd) {

    //                     $query->whereBetween(
    //                         DB::raw('DATE(clock_in)'),
    //                         [
    //                             $cutoffStart->toDateString(),
    //                             $cutoffEnd->toDateString(),
    //                         ]
    //                     )
    //                         ->orWhereBetween(
    //                             DB::raw('DATE(clock_out)'),
    //                             [
    //                                 $cutoffStart->toDateString(),
    //                                 $cutoffEnd->toDateString(),
    //                             ]
    //                         );
    //                 })
    //                 ->get()
    //                 ->unique('id')
    //                 ->values();

    //             // ========================================
    //             // BUILD ATTENDANCE DATES
    //             // ========================================

    //             $attendanceDates = collect();

    //             foreach ($attendanceRecords as $attendance) {

    //                 $attendanceDateValue =
    //                     $attendance->clock_in ?? $attendance->clock_out;

    //                 if (!$attendanceDateValue) {
    //                     continue;
    //                 }

    //                 $attendanceDate = Carbon::parse(
    //                     $attendanceDateValue
    //                 )->startOfDay();

    //                 if ($attendanceDate->lt(
    //                     $cutoffStart->copy()->startOfDay()
    //                 )) {
    //                     continue;
    //                 }

    //                 if ($attendanceDate->gt(
    //                     $cutoffEnd->copy()->startOfDay()
    //                 )) {
    //                     continue;
    //                 }

    //                 if ($attendanceDate->isWeekend()) {
    //                     continue;
    //                 }

    //                 $attendanceDates->push(
    //                     $attendanceDate->toDateString()
    //                 );
    //             }

    //             $attendanceDates = $attendanceDates
    //                 ->unique()
    //                 ->values();

    //             // ========================================
    //             // GET APPROVED LEAVES
    //             // ========================================

    //             $approvedLeaves = DB::table('leaves')
    //                 ->join(
    //                     'leave_types',
    //                     'leaves.leave_type_id',
    //                     '=',
    //                     'leave_types.id'
    //                 )
    //                 ->where('leaves.employee_id', $employee->id)
    //                 ->where('leaves.status', 'Approved')
    //                 ->where('leaves.is_archived', 0)
    //                 ->where('leave_types.is_archived', 0)
    //                 ->where(
    //                     'leaves.start_date',
    //                     '<=',
    //                     $cutoffEnd->toDateString()
    //                 )
    //                 ->where(
    //                     'leaves.end_date',
    //                     '>=',
    //                     $cutoffStart->toDateString()
    //                 )
    //                 ->select(
    //                     'leaves.*',
    //                     'leave_types.is_paid',
    //                     'leave_types.balance_group',
    //                     'leave_types.leave_name'
    //                 )
    //                 ->get();

    //             // ========================================
    //             // BUILD APPROVED AND PAID LEAVE DATES
    //             // ========================================

    //             $approvedLeaveDates = collect();

    //             $paidLeaveDates = collect();

    //             // PERSONAL LEAVE (SIL) FLAG
    //             $hasUsedSIL = false;

    //             foreach ($approvedLeaves as $leave) {

    //                 $leaveStart = Carbon::parse(
    //                     $leave->start_date
    //                 )->startOfDay();

    //                 $leaveEnd = Carbon::parse(
    //                     $leave->end_date
    //                 )->startOfDay();

    //                 // LIMIT TO PAYROLL CUTOFF

    //                 if ($leaveStart->lt(
    //                     $cutoffStart->copy()->startOfDay()
    //                 )) {
    //                     $leaveStart = $cutoffStart->copy()->startOfDay();
    //                 }

    //                 if ($leaveEnd->gt(
    //                     $cutoffEnd->copy()->startOfDay()
    //                 )) {
    //                     $leaveEnd = $cutoffEnd->copy()->startOfDay();
    //                 }

    //                 if ($leaveStart->gt($leaveEnd)) {
    //                     continue;
    //                 }

    //                 $leavePeriod = CarbonPeriod::create(
    //                     $leaveStart,
    //                     $leaveEnd
    //                 );

    //                 foreach ($leavePeriod as $leaveDate) {

    //                     // EXCLUDE WEEKENDS

    //                     if ($leaveDate->isWeekend()) {
    //                         continue;
    //                     }

    //                     $dateString = $leaveDate->toDateString();

    //                     // EXCLUDE HOLIDAYS

    //                     if ($holidays->has($dateString)) {
    //                         continue;
    //                     }

    //                     // ========================================
    //                     // PERSONAL LEAVE (SIL)
    //                     // DISQUALIFIES PERFECT ATTENDANCE
    //                     // ========================================

    //                     if (
    //                         stripos(
    //                             trim($leave->leave_name ?? ''),
    //                             'SIL'
    //                         ) !== false
    //                     ) {
    //                         $hasUsedSIL = true;
    //                     }

    //                     // DO NOT COUNT LEAVE IF EMPLOYEE HAS ATTENDANCE

    //                     if ($attendanceDates->contains($dateString)) {
    //                         continue;
    //                     }

    //                     // ALL APPROVED LEAVE DATES

    //                     $approvedLeaveDates->push($dateString);

    //                     // ONLY PAID LEAVE RECEIVES SALARY

    //                     if ((int) $leave->is_paid === 1) {
    //                         $paidLeaveDates->push($dateString);
    //                     }
    //                 }
    //             }

    //             // ========================================
    //             // REMOVE DUPLICATE LEAVE DATES
    //             // ========================================

    //             $approvedLeaveDates = $approvedLeaveDates
    //                 ->unique()
    //                 ->values();

    //             $paidLeaveDates = $paidLeaveDates
    //                 ->unique()
    //                 ->values();

    //             // ========================================
    //             // LEAVE SUMMARY
    //             // ========================================

    //             $approvedLeaveDays = $approvedLeaveDates->count();

    //             $paidLeaveDays = $paidLeaveDates->count();

    //             // PAID LEAVE PAY

    //             $paidLeavePay = $daily * $paidLeaveDays;

    //             // ========================================
    //             // PROCESS ATTENDANCE PAY
    //             // ========================================

    //             $normalPay = 0;

    //             $holidayPay = 0;

    //             $actualNormalWorkedDays = 0;

    //             $phHolidayWorkedDays = 0;

    //             $usHolidayPresentDays = 0;

    //             foreach ($attendanceRecords as $attendance) {

    //                 $attendanceDateValue =
    //                     $attendance->clock_in ?? $attendance->clock_out;

    //                 if (!$attendanceDateValue) {
    //                     continue;
    //                 }

    //                 $attendanceDate = Carbon::parse(
    //                     $attendanceDateValue
    //                 )->startOfDay();

    //                 $dateString = $attendanceDate->toDateString();

    //                 if ($attendanceDate->lt(
    //                     $cutoffStart->copy()->startOfDay()
    //                 )) {
    //                     continue;
    //                 }

    //                 if ($attendanceDate->gt(
    //                     $cutoffEnd->copy()->startOfDay()
    //                 )) {
    //                     continue;
    //                 }

    //                 if ($attendanceDate->isWeekend()) {
    //                     continue;
    //                 }

    //                 // ========================================
    //                 // HOLIDAY ATTENDANCE
    //                 // ========================================

    //                 if ($holidays->has($dateString)) {

    //                     $holiday = $holidays->get($dateString);

    //                     // US HOLIDAY: PRESENT BUT UNPAID

    //                     if (
    //                         $holiday->holidayType &&
    //                         strtoupper(
    //                             $holiday->holidayType->country ?? ''
    //                         ) === 'US'
    //                     ) {
    //                         $usHolidayPresentDays++;

    //                         continue;
    //                     }

    //                     // PH HOLIDAY PAY

    //                     $holidayRate = $holiday->holidayType->rate ?? 1;

    //                     $holidayPay += $daily * $holidayRate;

    //                     $phHolidayWorkedDays++;

    //                     continue;
    //                 }

    //                 // ========================================
    //                 // NORMAL WORKDAY
    //                 // ========================================

    //                 $normalPay += $daily;

    //                 $actualNormalWorkedDays++;
    //             }

    //             // ========================================
    //             // AUTOMATIC DAYS WORKED
    //             // ========================================

    //             $automaticDaysWorked =
    //                 $actualNormalWorkedDays
    //                 + $phHolidayWorkedDays;

    //             // ========================================
    //             // AUTOMATIC ABSENCES
    //             // ALL APPROVED LEAVES ARE EXCLUDED
    //             // ========================================

    //             $automaticAbsences = max(
    //                 $cutoffDays
    //                     - $actualNormalWorkedDays
    //                     - $approvedLeaveDays
    //                     - $phHolidayWorkedDays,
    //                 0
    //             );

    //             // ========================================
    //             // MANUAL DAYS WORKED / ABSENCES
    //             // ========================================

    //             $hasManualDaysWorked =
    //                 array_key_exists('days_worked', $employeeInput)
    //                 && $employeeInput['days_worked'] !== null;

    //             $hasManualAbsences =
    //                 array_key_exists('absences', $employeeInput)
    //                 && $employeeInput['absences'] !== null;

    //             // FINAL DAYS WORKED

    //             if ($hasManualDaysWorked) {
    //                 $paidDays = (float) $employeeInput['days_worked'];
    //             } else {
    //                 $paidDays = $automaticDaysWorked;
    //             }

    //             // FINAL ABSENCES

    //             if ($hasManualAbsences) {
    //                 $absences = (float) $employeeInput['absences'];
    //             } else {
    //                 $absences = $automaticAbsences;
    //             }

    //             // ========================================
    //             // PRESENT DAYS
    //             // ========================================

    //             $presentDays =
    //                 $paidDays
    //                 + $approvedLeaveDays
    //                 + $usHolidayPresentDays;

    //             // ========================================
    //             // MANUAL DAYS WORKED PAY ADJUSTMENT
    //             // ========================================

    //             if ($hasManualDaysWorked) {
    //                 $normalPay = $daily * $paidDays;
    //             }

    //             // ========================================
    //             // NIGHT DIFFERENTIAL
    //             // ========================================

    //             $nightHours = $employee->night_hours ?? 0;

    //             $nightRate = $employee->night_rate ?? 10;

    //             $nightDiffDays = $hasManualDaysWorked
    //                 ? $paidDays
    //                 : $actualNormalWorkedDays;

    //             $totalNightDiff =
    //                 $hourlyRate
    //                 * ($nightRate / 100)
    //                 * $nightHours
    //                 * $nightDiffDays;

    //             // ========================================
    //             // OVERTIME PAY
    //             // ========================================

    //             $overtimePay = $overtime * ($hourlyRate * 1.25);

    //             // ========================================
    //             // GROSS BASE
    //             // ========================================

    //             $grossBase =
    //                 $normalPay
    //                 + $holidayPay
    //                 + $overtimePay;

    //             // ========================================
    //             // CHECK LATE ATTENDANCE
    //             // ========================================

    //             $hasLate = Attendance::where(
    //                 'employee_id',
    //                 $employee->id
    //             )
    //                 ->where(function ($query) {

    //                     $query->where('status', 'Late')
    //                         ->orWhere('is_late', 1);
    //                 })
    //                 ->where(function ($query) use ($cutoffStart, $cutoffEnd) {

    //                     $query->whereBetween(
    //                         DB::raw('DATE(clock_in)'),
    //                         [
    //                             $cutoffStart->toDateString(),
    //                             $cutoffEnd->toDateString(),
    //                         ]
    //                     )
    //                         ->orWhereBetween(
    //                             DB::raw('DATE(clock_out)'),
    //                             [
    //                                 $cutoffStart->toDateString(),
    //                                 $cutoffEnd->toDateString(),
    //                             ]
    //                         );
    //                 })
    //                 ->exists();

    //             // ========================================
    //             // PERFECT ATTENDANCE DEBUG
    //             // ========================================

    //             $payDate = Carbon::parse($validated['pay_date']);

    //             Log::info(
    //                 '========== PAYROLL PERFECT ATTENDANCE DEBUG ==========',
    //                 [
    //                     'employee_id' => $employee->id,
    //                     'payroll_period_id' => $payrollPeriod->id,
    //                     'pay_date' => $validated['pay_date'],
    //                     'pay_date_day' => $payDate->day,
    //                     'days_worked' => $paidDays,
    //                     'present_days' => $presentDays,
    //                     'approved_leave_days' => $approvedLeaveDays,
    //                     'paid_leave_days' => $paidLeaveDays,
    //                     'has_used_sil' => $hasUsedSIL,
    //                     'absences' => $absences,
    //                     'has_late' => $hasLate,
    //                     'cutoff_start' => $cutoffStart->toDateString(),
    //                     'cutoff_end' => $cutoffEnd->toDateString(),
    //                 ]
    //             );

    //             // ========================================
    //             // GET EMPLOYEE ALLOWANCES
    //             // ========================================

    //             $allowances = DB::table('employee_allowance')
    //                 ->join(
    //                     'allowance_types',
    //                     'employee_allowance.allowance_type_id',
    //                     '=',
    //                     'allowance_types.id'
    //                 )
    //                 ->where(
    //                     'employee_allowance.employee_id',
    //                     $employee->id
    //                 )
    //                 ->where('allowance_types.is_archived', 0)
    //                 ->select(
    //                     'allowance_types.id as allowance_type_id',
    //                     'allowance_types.type_name',
    //                     'employee_allowance.amount'
    //                 )
    //                 ->get();

    //             Log::info('EMPLOYEE ALLOWANCES RETRIEVED', [
    //                 'employee_id' => $employee->id,
    //                 'allowances_count' => $allowances->count(),
    //                 'allowances' => $allowances->toArray(),
    //             ]);

    //             // ========================================
    //             // CALCULATE ALLOWANCES
    //             // ========================================

    //             $totalAllowances = 0;

    //             $allowanceRecords = [];

    //             foreach ($allowances as $allowance) {

    //                 $allowanceAmount = 0;

    //                 Log::info('PROCESSING PAYROLL ALLOWANCE', [
    //                     'employee_id' => $employee->id,
    //                     'allowance_type_id' => $allowance->allowance_type_id,
    //                     'allowance_name' => $allowance->type_name,
    //                     'assigned_amount' => $allowance->amount,
    //                 ]);

    //                 // ========================================
    //                 // PERFECT ATTENDANCE
    //                 // ALLOWANCE TYPE ID 12
    //                 // ========================================

    //                 if ((int) $allowance->allowance_type_id === 12) {

    //                     $isPayDateFifth = $payDate->day === 5;

    //                     $hasNoAbsences = (float) $absences <= 0;

    //                     $hasNoLate = !$hasLate;

    //                     $hasNoSIL = !$hasUsedSIL;

    //                     Log::info('PERFECT ATTENDANCE ELIGIBILITY CHECK', [
    //                         'employee_id' => $employee->id,
    //                         'pay_date' => $validated['pay_date'],
    //                         'is_pay_date_fifth' => $isPayDateFifth,
    //                         'absences' => $absences,
    //                         'has_no_absences' => $hasNoAbsences,
    //                         'has_late' => $hasLate,
    //                         'has_no_late' => $hasNoLate,
    //                         'has_used_sil' => $hasUsedSIL,
    //                         'has_no_sil' => $hasNoSIL,
    //                         'assigned_amount' => $allowance->amount,
    //                     ]);

    //                     if (
    //                         $isPayDateFifth &&
    //                         $hasNoAbsences &&
    //                         $hasNoLate &&
    //                         $hasNoSIL
    //                     ) {

    //                         $allowanceAmount = (float) $allowance->amount;

    //                         Log::info('PERFECT ATTENDANCE APPROVED', [
    //                             'employee_id' => $employee->id,
    //                             'allowance_amount' => $allowanceAmount,
    //                         ]);
    //                     } else {

    //                         $allowanceAmount = 0;

    //                         $failedConditions = [];

    //                         if (!$isPayDateFifth) {
    //                             $failedConditions[] = 'Pay date is not the 5th.';
    //                         }

    //                         if (!$hasNoAbsences) {
    //                             $failedConditions[] = 'Employee has absences.';
    //                         }

    //                         if (!$hasNoLate) {
    //                             $failedConditions[] = 'Employee has Late attendance.';
    //                         }

    //                         if (!$hasNoSIL) {
    //                             $failedConditions[] = 'Employee used Personal Leave (SIL).';
    //                         }

    //                         Log::warning('PERFECT ATTENDANCE REJECTED', [
    //                             'employee_id' => $employee->id,
    //                             'failed_conditions' => $failedConditions,
    //                         ]);
    //                     }
    //                 } else {

    //                     // NORMAL ALLOWANCE: MONTHLY AMOUNT / 2

    //                     $allowanceAmount = (float) $allowance->amount / 2;
    //                 }

    //                 Log::info('PAYROLL ALLOWANCE CALCULATION RESULT', [
    //                     'employee_id' => $employee->id,
    //                     'allowance_type_id' => $allowance->allowance_type_id,
    //                     'allowance_name' => $allowance->type_name,
    //                     'assigned_amount' => $allowance->amount,
    //                     'calculated_amount' => $allowanceAmount,
    //                 ]);

    //                 if ($allowanceAmount > 0) {

    //                     $totalAllowances += $allowanceAmount;

    //                     $allowanceRecords[] = [
    //                         'allowance_type_id' => $allowance->allowance_type_id,
    //                         'amount' => $allowanceAmount,
    //                     ];
    //                 }
    //             }

    //             // ========================================
    //             // FINAL ALLOWANCE SUMMARY
    //             // ========================================

    //             Log::info('FINAL PAYROLL ALLOWANCE SUMMARY', [
    //                 'employee_id' => $employee->id,
    //                 'total_allowances' => $totalAllowances,
    //                 'allowance_records' => $allowanceRecords,
    //             ]);

    //             // ========================================
    //             // GROSS INCLUDING ALLOWANCES
    //             // ========================================

    //             $grossWithAllowances =
    //                 $grossBase
    //                 + $paidLeavePay
    //                 + $totalAllowances
    //                 + $totalNightDiff;

    //             // ========================================
    //             // GET EMPLOYEE BENEFITS
    //             // ========================================

    //             $benefits = DB::table('employee_benefit')
    //                 ->join(
    //                     'benefit_types',
    //                     'employee_benefit.benefit_type_id',
    //                     '=',
    //                     'benefit_types.id'
    //                 )
    //                 ->where(
    //                     'employee_benefit.employee_id',
    //                     $employee->id
    //                 )
    //                 ->where('benefit_types.is_active', 1)
    //                 ->where('benefit_types.is_archived', 0)
    //                 ->select(
    //                     'benefit_types.id as benefit_type_id',
    //                     'benefit_types.benefit_name',
    //                     'employee_benefit.amount'
    //                 )
    //                 ->get();

    //             // ========================================
    //             // BENEFIT DEDUCTIONS
    //             // ========================================

    //             $totalBenefitDeductions = 0;

    //             $benefitRecords = [];

    //             foreach ($benefits as $benefit) {

    //                 $deductionAmount = $benefit->amount / 2;

    //                 $totalBenefitDeductions += $deductionAmount;

    //                 $benefitRecords[] = [
    //                     'benefit_type_id' => $benefit->benefit_type_id,
    //                     'amount' => $deductionAmount,
    //                 ];
    //             }

    //             // ========================================
    //             // LATE DEDUCTIONS
    //             // ========================================

    //             $totalLateDeductions = Attendance::where(
    //                 'employee_id',
    //                 $employee->id
    //             )
    //                 ->whereIn('status', [
    //                     'Present',
    //                     'Late',
    //                 ])
    //                 ->where(function ($query) use ($cutoffStart, $cutoffEnd) {

    //                     $query->whereBetween(
    //                         DB::raw('DATE(clock_in)'),
    //                         [
    //                             $cutoffStart->toDateString(),
    //                             $cutoffEnd->toDateString(),
    //                         ]
    //                     )
    //                         ->orWhereBetween(
    //                             DB::raw('DATE(clock_out)'),
    //                             [
    //                                 $cutoffStart->toDateString(),
    //                                 $cutoffEnd->toDateString(),
    //                             ]
    //                         );
    //                 })
    //                 ->sum('late_deduction');

    //             // ========================================
    //             // GET ACTIVE LOANS
    //             // ========================================

    //             $loans = Loan::where(
    //                 'employee_id',
    //                 $employee->id
    //             )
    //                 ->where('is_archived', 0)
    //                 ->whereIn('status', [
    //                     'active',
    //                     'Active',
    //                 ])
    //                 ->get();

    //             // ========================================
    //             // LOAN DEDUCTIONS
    //             // ========================================

    //             $totalLoanDeductions = 0;

    //             $loanRecords = [];

    //             foreach ($loans as $loan) {

    //                 $loanDeduction = $loan->monthly_amortization / 2;

    //                 if (
    //                     isset($loan->remaining_balance) &&
    //                     $loan->remaining_balance !== null
    //                 ) {

    //                     $loanDeduction = min(
    //                         $loanDeduction,
    //                         $loan->remaining_balance
    //                     );
    //                 }

    //                 if ($loanDeduction <= 0) {
    //                     continue;
    //                 }

    //                 $totalLoanDeductions += $loanDeduction;

    //                 $loanRecords[] = [
    //                     'loan' => $loan,
    //                     'amount' => $loanDeduction,
    //                 ];
    //             }

    //             // ========================================
    //             // TOTAL DEDUCTIONS
    //             // ========================================

    //             $totalDeductions =
    //                 $totalBenefitDeductions
    //                 + $totalLoanDeductions
    //                 + $totalLateDeductions;

    //             // ========================================
    //             // NET PAY
    //             // ========================================

    //             $netPay =
    //                 $grossWithAllowances
    //                 - $totalDeductions;

    //             // ========================================
    //             // CREATE PAYROLL RECORD
    //             // ========================================

    //             $payrollRecord = PayrollRecord::create([

    //                 'payroll_period_id' => $payrollPeriod->id,

    //                 'employee_id' => $employee->id,

    //                 'daily_rate' => $daily,

    //                 'days_worked' => $paidDays,

    //                 'present_days' => $presentDays,

    //                 'overtime_hours' => $overtime,

    //                 'absences' => $absences,

    //                 'holiday_pay' => $holidayPay,

    //                 'night_diff_pay' => $totalNightDiff,

    //                 'gross_base' => $grossBase,

    //                 'leave_pay' => $paidLeavePay,

    //                 'gross_pay' => $grossWithAllowances,

    //                 'total_allowances' => $totalAllowances,

    //                 'total_loan_deductions' => $totalLoanDeductions,

    //                 'total_late_deductions' => $totalLateDeductions,

    //                 'total_deductions' => $totalDeductions,

    //                 'net_pay' => $netPay,

    //                 'remarks' => $employeeInput['remarks'] ?? null,

    //             ]);

    //             // ========================================
    //             // DEBUG: PAYROLL RECORD CREATED
    //             // ========================================

    //             Log::info('PAYROLL RECORD CREATED', [
    //                 'employee_id' => $employee->id,
    //                 'payroll_record_id' => $payrollRecord->id,
    //                 'days_worked' => $paidDays,
    //                 'present_days' => $presentDays,
    //                 'approved_leave_days' => $approvedLeaveDays,
    //                 'paid_leave_days' => $paidLeaveDays,
    //                 'has_used_sil' => $hasUsedSIL,
    //                 'absences' => $absences,
    //                 'total_allowances' => $totalAllowances,
    //                 'gross_pay' => $grossWithAllowances,
    //                 'net_pay' => $netPay,
    //             ]);

    //             // ========================================
    //             // SAVE BENEFIT DEDUCTIONS
    //             // ========================================

    //             foreach ($benefitRecords as $benefitRecord) {

    //                 PayrollDeduction::create([
    //                     'payroll_record_id' => $payrollRecord->id,
    //                     'benefit_type_id' => $benefitRecord['benefit_type_id'],
    //                     'deduction_amount' => $benefitRecord['amount'],
    //                 ]);
    //             }

    //             // ========================================
    //             // SAVE LOAN DEDUCTIONS + UPDATE BALANCE
    //             // ========================================

    //             foreach ($loanRecords as $loanRecord) {

    //                 $loan = $loanRecord['loan'];

    //                 $deductionAmount = $loanRecord['amount'];

    //                 PayrollDeduction::create([
    //                     'payroll_record_id' => $payrollRecord->id,
    //                     'loan_id' => $loan->id,
    //                     'deduction_amount' => $deductionAmount,
    //                 ]);

    //                 if (
    //                     isset($loan->remaining_balance) &&
    //                     $loan->remaining_balance !== null
    //                 ) {

    //                     $newBalance =
    //                         $loan->remaining_balance - $deductionAmount;

    //                     if ($newBalance <= 0) {

    //                         $loan->remaining_balance = 0;

    //                         $loan->status = 'paid';
    //                     } else {

    //                         $loan->remaining_balance = $newBalance;
    //                     }

    //                     $loan->save();
    //                 }
    //             }

    //             // ========================================
    //             // SAVE ALLOWANCES
    //             // ========================================

    //             foreach ($allowanceRecords as $allowanceRecord) {

    //                 $savedAllowance = PayrollAllowance::create([
    //                     'payroll_record_id' => $payrollRecord->id,
    //                     'allowance_type_id' => $allowanceRecord['allowance_type_id'],
    //                     'allowance_amount' => $allowanceRecord['amount'],
    //                 ]);

    //                 Log::info('PAYROLL ALLOWANCE SAVED', [
    //                     'employee_id' => $employee->id,
    //                     'payroll_record_id' => $payrollRecord->id,
    //                     'payroll_allowance_id' => $savedAllowance->id,
    //                     'allowance_type_id' => $savedAllowance->allowance_type_id,
    //                     'allowance_amount' => $savedAllowance->allowance_amount,
    //                 ]);
    //             }

    //             // ========================================
    //             // VERIFY PERFECT ATTENDANCE IN SAVED RECORDS
    //             // ========================================

    //             $savedPerfectAttendance = PayrollAllowance::where(
    //                 'payroll_record_id',
    //                 $payrollRecord->id
    //             )
    //                 ->where('allowance_type_id', 12)
    //                 ->first();

    //             Log::info('PERFECT ATTENDANCE SAVE VERIFICATION', [
    //                 'employee_id' => $employee->id,
    //                 'payroll_record_id' => $payrollRecord->id,
    //                 'perfect_attendance_saved' => $savedPerfectAttendance !== null,
    //                 'saved_amount' => $savedPerfectAttendance->allowance_amount ?? 0,
    //             ]);
    //         }

    //         // ========================================
    //         // COMMIT
    //         // ========================================

    //         DB::commit();

    //         // ========================================
    //         // SUCCESS RESPONSE
    //         // ========================================

    //         return response()->json([
    //             'isSuccess' => true,
    //             'message' => 'Payroll period created and processed successfully.',
    //             'data' => $payrollPeriod,
    //         ], 201);
    //     } catch (\Exception $e) {

    //         // ========================================
    //         // ROLLBACK
    //         // ========================================

    //         DB::rollBack();

    //         Log::error('PAYROLL PERIOD CREATION FAILED', [
    //             'message' => $e->getMessage(),
    //             'file' => $e->getFile(),
    //             'line' => $e->getLine(),
    //         ]);

    //         return response()->json([
    //             'isSuccess' => false,
    //             'message' => 'Failed to create payroll period.',
    //             'error' => $e->getMessage(),
    //         ], 500);
    //     }
    // }


    public function updatePayrollPeriod(Request $request, $id)
    {

        $validated = $request->validate([

            'period_name' => 'required|string|max:255',

            'pay_date' => 'required|date',

            'cutoff_start_date' => 'required|date',

            'cutoff_end_date' => 'required|date|after_or_equal:cutoff_start_date',

            'employees' => 'required|array|min:1',


            'employees.*.remarks' => 'nullable|string',

            'employees.*.days_worked' => 'nullable|numeric|min:0',

            'employees.*.absences' => 'nullable|numeric|min:0',

            'employees.*.overtime_hours' => 'nullable|numeric|min:0',
            'employees.*.employee_id' => 'required|integer|exists:employees,id|distinct',

        ]);

        DB::beginTransaction();

        try {

            // CUTOFF DATES

            $cutoffStart = Carbon::parse($validated['cutoff_start_date'])->startOfDay();

            $cutoffEnd = Carbon::parse($validated['cutoff_end_date'])->endOfDay();
            // GET EXISTING PAYROLL PERIOD
            $payrollPeriod = PayrollPeriod::where('id', $id)
                ->lockForUpdate()
                ->first();

            if (!$payrollPeriod) {
                DB::rollBack();
                return response()->json([
                    'isSuccess' => false,
                    'message' => 'Payroll period not found.',
                ], 404);
            }

            if (strtolower($payrollPeriod->status) !== 'draft') {
                DB::rollBack();
                return response()->json([
                    'isSuccess' => false,
                    'message' => 'Only draft payroll periods can be updated.',
                ], 422);
            }

            // UPDATE PAYROLL PERIOD DETAILS
            $payrollPeriod->update([
                'period_name' => $validated['period_name'],
                'pay_date' => $validated['pay_date'],
                'cutoff_start_date' => $validated['cutoff_start_date'],
                'cutoff_end_date' => $validated['cutoff_end_date'],
            ]);

            // GET HOLIDAYS WITHIN CUTOFF

            $holidays = Holiday::with('holidayType')

                ->whereBetween('holiday_date', [

                    $cutoffStart->toDateString(),

                    $cutoffEnd->toDateString(),

                ])

                ->where('is_archived', 0)

                ->get()

                ->keyBy(function ($holiday) {

                    return Carbon::parse($holiday->holiday_date)->toDateString();
                });

            // CALCULATE TOTAL WORKING DAYS

            $cutoffDays = 0;

            $cutoffPeriod = CarbonPeriod::create(

                $cutoffStart->copy()->startOfDay(),

                $cutoffEnd->copy()->startOfDay()

            );

            foreach ($cutoffPeriod as $date) {

                if ($date->isWeekend()) {

                    continue;
                }

                $dateString = $date->toDateString();

                if ($holidays->has($dateString)) {

                    continue;
                }

                $cutoffDays++;
            }

            // LOOP THROUGH SELECTED EMPLOYEES

            foreach ($validated['employees'] as $employeeInput) {

                // GET EMPLOYEE

                $employee = Employee::where('id', $employeeInput['employee_id'])

                    ->where('is_active', 1)

                    ->where('is_archived', 0)

                    ->first();

                if (!$employee) {
                    throw new Exception(
                        'Employee with ID ' . $employeeInput['employee_id'] .
                            ' was not found or is inactive.'
                    );
                }

                // GET EXISTING PAYROLL RECORD FOR THIS EMPLOYEE
                $existingPayrollRecord = PayrollRecord::where('payroll_period_id', $payrollPeriod->id)
                    ->where('employee_id', $employee->id)
                    ->where('is_archived', 0)
                    ->lockForUpdate()
                    ->first();

                // RESTORE PREVIOUS LOAN DEDUCTIONS BEFORE RECALCULATING
                if ($existingPayrollRecord) {
                    // Keep historical payroll details instead of deleting them.
                    if (
                        !\Illuminate\Support\Facades\Schema::hasColumn('payroll_deductions', 'is_archived') ||
                        !\Illuminate\Support\Facades\Schema::hasColumn('payroll_allowances', 'is_archived')
                    ) {
                        throw new Exception(
                            'Add an is_archived column to payroll_deductions and payroll_allowances before recalculating an existing payroll period.'
                        );
                    }

                    $previousLoanDeductions = PayrollDeduction::where(
                        'payroll_record_id',
                        $existingPayrollRecord->id
                    )
                        ->whereNotNull('loan_id')
                        ->where('is_archived', 0)
                        ->get();

                    foreach ($previousLoanDeductions as $previousDeduction) {
                        $previousLoan = Loan::where('id', $previousDeduction->loan_id)
                            ->lockForUpdate()
                            ->first();

                        if ($previousLoan && $previousLoan->remaining_balance !== null) {
                            $previousLoan->remaining_balance += (float) $previousDeduction->deduction_amount;

                            if ($previousLoan->remaining_balance > 0 && strtolower($previousLoan->status) === 'paid') {
                                $previousLoan->status = 'active';
                            }

                            $previousLoan->save();
                        }
                    }

                    PayrollDeduction::where('payroll_record_id', $existingPayrollRecord->id)
                        ->where('is_archived', 0)
                        ->update(['is_archived' => 1]);

                    PayrollAllowance::where('payroll_record_id', $existingPayrollRecord->id)
                        ->where('is_archived', 0)
                        ->update(['is_archived' => 1]);
                }

                // OVERTIME

                $approvedOvertimeHours = OvertimeRequest::where(

                    'employee_id',

                    $employee->id

                )

                    ->where('is_archived', 0)

                    ->where('status', 'Approved')

                    ->whereBetween('overtime_date', [

                        $cutoffStart->toDateString(),

                        $cutoffEnd->toDateString(),

                    ])

                    ->sum('total_hours');

                // MANUAL OVERTIME OVERRIDE

                $hasManualOvertime =

                    array_key_exists('overtime_hours', $employeeInput)

                    && $employeeInput['overtime_hours'] !== null;

                if ($hasManualOvertime) {

                    $overtime = (float) $employeeInput['overtime_hours'];
                } else {

                    $overtime = (float) $approvedOvertimeHours;
                }

                // DAILY / HOURLY RATE

                $daily = (float) $employee->base_salary;

                $hourlyRate = $daily / 8;

                // GET ATTENDANCE RECORDS

                $attendanceRecords = Attendance::where(

                    'employee_id',

                    $employee->id

                )

                    ->whereIn('status', [

                        'Present',

                        'Late',

                    ])

                    ->where(function ($query) use ($cutoffStart, $cutoffEnd) {

                        $query->whereBetween(

                            DB::raw('DATE(clock_in)'),

                            [

                                $cutoffStart->toDateString(),

                                $cutoffEnd->toDateString(),

                            ]

                        )

                            ->orWhereBetween(

                                DB::raw('DATE(clock_out)'),

                                [

                                    $cutoffStart->toDateString(),

                                    $cutoffEnd->toDateString(),

                                ]

                            );
                    })

                    ->get()

                    ->unique('id')

                    ->values();

                // BUILD ATTENDANCE DATES

                $attendanceDates = collect();

                foreach ($attendanceRecords as $attendance) {

                    $attendanceDateValue =

                        $attendance->clock_in ?? $attendance->clock_out;

                    if (!$attendanceDateValue) {

                        continue;
                    }

                    $attendanceDate = Carbon::parse($attendanceDateValue)->startOfDay();

                    if ($attendanceDate->lt($cutoffStart->copy()->startOfDay())) {

                        continue;
                    }

                    if ($attendanceDate->gt($cutoffEnd->copy()->startOfDay())) {

                        continue;
                    }

                    if ($attendanceDate->isWeekend()) {

                        continue;
                    }

                    $attendanceDates->push($attendanceDate->toDateString());
                }

                $attendanceDates = $attendanceDates

                    ->unique()

                    ->values();

                // GET APPROVED LEAVES

                $approvedLeaves = DB::table('leaves')

                    ->where('employee_id', $employee->id)

                    ->where('status', 'Approved')

                    ->where('is_archived', 0)

                    ->where(function ($query) use ($cutoffStart, $cutoffEnd) {

                        $query->whereBetween(

                            'start_date',

                            [

                                $cutoffStart->toDateString(),

                                $cutoffEnd->toDateString(),

                            ]

                        )

                            ->orWhereBetween(

                                'end_date',

                                [

                                    $cutoffStart->toDateString(),

                                    $cutoffEnd->toDateString(),

                                ]

                            )

                            ->orWhere(function ($q) use ($cutoffStart, $cutoffEnd) {

                                $q->where(

                                    'start_date',

                                    '<=',

                                    $cutoffStart->toDateString()

                                )

                                    ->where(

                                        'end_date',

                                        '>=',

                                        $cutoffEnd->toDateString()

                                    );
                            });
                    })

                    ->get();

                // BUILD PAID LEAVE DATES

                $paidLeaveDates = collect();

                foreach ($approvedLeaves as $leave) {

                    $leaveStart = Carbon::parse($leave->start_date)->startOfDay();

                    $leaveEnd = Carbon::parse($leave->end_date)->startOfDay();

                    if ($leaveStart->lt($cutoffStart->copy()->startOfDay())) {

                        $leaveStart = $cutoffStart->copy()->startOfDay();
                    }

                    if ($leaveEnd->gt($cutoffEnd->copy()->startOfDay())) {

                        $leaveEnd = $cutoffEnd->copy()->startOfDay();
                    }

                    if ($leaveStart->gt($leaveEnd)) {

                        continue;
                    }

                    $leavePeriod = CarbonPeriod::create(

                        $leaveStart,

                        $leaveEnd

                    );

                    foreach ($leavePeriod as $leaveDate) {

                        if ($leaveDate->isWeekend()) {

                            continue;
                        }

                        $dateString = $leaveDate->toDateString();

                        // Do not count a leave date if the employee has attendance

                        if ($attendanceDates->contains($dateString)) {

                            continue;
                        }

                        $paidLeaveDates->push($dateString);
                    }
                }

                $paidLeaveDates = $paidLeaveDates

                    ->unique()

                    ->values();

                // PROCESS ATTENDANCE PAY

                $normalPay = 0;

                $holidayPay = 0;

                $actualNormalWorkedDays = 0;

                $phHolidayWorkedDays = 0;

                $usHolidayPresentDays = 0;

                foreach ($attendanceRecords as $attendance) {

                    $attendanceDateValue =

                        $attendance->clock_in ?? $attendance->clock_out;

                    if (!$attendanceDateValue) {

                        continue;
                    }

                    $attendanceDate = Carbon::parse($attendanceDateValue)->startOfDay();

                    $dateString = $attendanceDate->toDateString();

                    if ($attendanceDate->lt($cutoffStart->copy()->startOfDay())) {

                        continue;
                    }

                    if ($attendanceDate->gt($cutoffEnd->copy()->startOfDay())) {

                        continue;
                    }

                    if ($attendanceDate->isWeekend()) {

                        continue;
                    }

                    if ($holidays->has($dateString)) {

                        $holiday = $holidays->get($dateString);

                        // US HOLIDAY: PRESENT BUT UNPAID

                        if (

                            $holiday->holidayType &&

                            strtoupper($holiday->holidayType->country ?? '') === 'US'

                        ) {

                            $usHolidayPresentDays++;

                            continue;
                        }

                        // PH HOLIDAY PAY

                        $holidayRate = $holiday->holidayType->rate ?? 1;

                        $holidayPay += $daily * $holidayRate;

                        $phHolidayWorkedDays++;

                        continue;
                    }

                    // NORMAL WORKDAY

                    $normalPay += $daily;

                    $actualNormalWorkedDays++;
                }

                // PAID LEAVE DAYS

                $paidLeaveDays = $paidLeaveDates->count();

                // PAID LEAVE PAY

                $paidLeavePay = $daily * $paidLeaveDays;

                // AUTOMATIC DAYS WORKED

                // Approved leave is NOT included in days_worked.

                $automaticDaysWorked =

                    $actualNormalWorkedDays

                    + $phHolidayWorkedDays;

                // AUTOMATIC ABSENCES

                // Approved leave does NOT count as an absence.

                $automaticAbsences = max(

                    $cutoffDays

                        - $actualNormalWorkedDays

                        - $paidLeaveDays

                        - $phHolidayWorkedDays,

                    0

                );

                // MANUAL DAYS WORKED / ABSENCES

                $hasManualDaysWorked =

                    array_key_exists('days_worked', $employeeInput)

                    && $employeeInput['days_worked'] !== null;

                $hasManualAbsences =

                    array_key_exists('absences', $employeeInput)

                    && $employeeInput['absences'] !== null;

                // FINAL DAYS WORKED

                if ($hasManualDaysWorked) {

                    $paidDays = (float) $employeeInput['days_worked'];
                } else {

                    $paidDays = $automaticDaysWorked;
                }

                // FINAL ABSENCES

                if ($hasManualAbsences) {

                    $absences = (float) $employeeInput['absences'];
                } else {

                    $absences = $automaticAbsences;
                }

                // PRESENT DAYS

                // Worked days + approved leave days + US holiday attendance.

                $presentDays =

                    $paidDays

                    + $paidLeaveDays

                    + $usHolidayPresentDays;

                // MANUAL DAYS WORKED PAY ADJUSTMENT

                if ($hasManualDaysWorked) {

                    $normalPay = $daily * $paidDays;
                }

                // NIGHT DIFFERENTIAL

                $nightHours = $employee->night_hours ?? 0;

                $nightRate = $employee->night_rate ?? 10;

                $nightDiffPerDay =

                    $hourlyRate

                    * ($nightRate / 100)

                    * $nightHours;

                $nightDiffDays = $hasManualDaysWorked

                    ? $paidDays

                    : $actualNormalWorkedDays;

                $totalNightDiff =

                    $hourlyRate

                    * ($nightRate / 100)

                    * $nightHours

                    * $nightDiffDays;

                // OVERTIME

                $overtimePay = $overtime * ($hourlyRate * 1.25);

                // GROSS BASE

                $grossBase =

                    $normalPay

                    + $holidayPay

                    + $overtimePay;

                // CHECK LATE ATTENDANCE

                // Checks both status and is_late from the attendance table.

                $hasLate = Attendance::where(

                    'employee_id',

                    $employee->id

                )

                    ->where(function ($query) {

                        $query->where('status', 'Late')

                            ->orWhere('is_late', 1);
                    })

                    ->where(function ($query) use ($cutoffStart, $cutoffEnd) {

                        $query->whereBetween(

                            DB::raw('DATE(clock_in)'),

                            [

                                $cutoffStart->toDateString(),

                                $cutoffEnd->toDateString(),

                            ]

                        )

                            ->orWhereBetween(

                                DB::raw('DATE(clock_out)'),

                                [

                                    $cutoffStart->toDateString(),

                                    $cutoffEnd->toDateString(),

                                ]

                            );
                    })

                    ->exists();

                // PERFECT ATTENDANCE DEBUG

                $payDate = Carbon::parse($validated['pay_date']);

                Log::info('========== PAYROLL PERFECT ATTENDANCE DEBUG ==========', [

                    'employee_id' => $employee->id,

                    'payroll_period_id' => $payrollPeriod->id,

                    'pay_date' => $validated['pay_date'],

                    'pay_date_day' => $payDate->day,

                    'days_worked' => $paidDays,

                    'present_days' => $presentDays,

                    'paid_leave_days' => $paidLeaveDays,

                    'absences' => $absences,

                    'has_late' => $hasLate,

                    'cutoff_start' => $cutoffStart->toDateString(),

                    'cutoff_end' => $cutoffEnd->toDateString(),

                ]);

                // GET EMPLOYEE ALLOWANCES

                $allowances = DB::table('employee_allowance')

                    ->join(

                        'allowance_types',

                        'employee_allowance.allowance_type_id',

                        '=',

                        'allowance_types.id'

                    )

                    ->where(

                        'employee_allowance.employee_id',

                        $employee->id

                    )

                    ->where('allowance_types.is_archived', 0)

                    ->select(

                        'allowance_types.id as allowance_type_id',

                        'allowance_types.type_name',

                        'employee_allowance.amount'

                    )

                    ->get();

                // DEBUG: RETRIEVED ALLOWANCES

                Log::info('EMPLOYEE ALLOWANCES RETRIEVED', [

                    'employee_id' => $employee->id,

                    'allowances_count' => $allowances->count(),

                    'allowances' => $allowances->toArray(),

                ]);

                // CALCULATE ALLOWANCES

                $totalAllowances = 0;

                $allowanceRecords = [];

                foreach ($allowances as $allowance) {

                    $allowanceAmount = 0;

                    Log::info('PROCESSING PAYROLL ALLOWANCE', [

                        'employee_id' => $employee->id,

                        'allowance_type_id' => $allowance->allowance_type_id,

                        'allowance_name' => $allowance->type_name,

                        'assigned_amount' => $allowance->amount,

                    ]);

                    // PERFECT ATTENDANCE

                    if ((int) $allowance->allowance_type_id === 12) {

                        $isPayDateFifth = $payDate->day === 5;

                        $hasNoAbsences = (float) $absences <= 0;

                        $hasNoLate = !$hasLate;

                        Log::info('PERFECT ATTENDANCE ELIGIBILITY CHECK', [

                            'employee_id' => $employee->id,

                            'pay_date' => $validated['pay_date'],

                            'is_pay_date_fifth' => $isPayDateFifth,

                            'absences' => $absences,

                            'has_no_absences' => $hasNoAbsences,

                            'has_late' => $hasLate,

                            'has_no_late' => $hasNoLate,

                            'assigned_amount' => $allowance->amount,

                        ]);

                        if (

                            $isPayDateFifth &&

                            $hasNoAbsences &&

                            $hasNoLate

                        ) {

                            $allowanceAmount = (float) $allowance->amount;

                            Log::info('PERFECT ATTENDANCE APPROVED', [

                                'employee_id' => $employee->id,

                                'allowance_amount' => $allowanceAmount,

                            ]);
                        } else {

                            $allowanceAmount = 0;

                            $failedConditions = [];

                            if (!$isPayDateFifth) {

                                $failedConditions[] = 'Pay date is not the 5th.';
                            }

                            if (!$hasNoAbsences) {

                                $failedConditions[] = 'Employee has absences.';
                            }

                            if (!$hasNoLate) {

                                $failedConditions[] = 'Employee has Late attendance.';
                            }

                            Log::warning('PERFECT ATTENDANCE REJECTED', [

                                'employee_id' => $employee->id,

                                'failed_conditions' => $failedConditions,

                            ]);
                        }
                    } else {

                        // NORMAL ALLOWANCE: MONTHLY AMOUNT / 2

                        $allowanceAmount = (float) $allowance->amount / 2;
                    }

                    Log::info('PAYROLL ALLOWANCE CALCULATION RESULT', [

                        'employee_id' => $employee->id,

                        'allowance_type_id' => $allowance->allowance_type_id,

                        'allowance_name' => $allowance->type_name,

                        'assigned_amount' => $allowance->amount,

                        'calculated_amount' => $allowanceAmount,

                    ]);

                    if ($allowanceAmount > 0) {

                        $totalAllowances += $allowanceAmount;

                        $allowanceRecords[] = [

                            'allowance_type_id' => $allowance->allowance_type_id,

                            'amount' => $allowanceAmount,

                        ];
                    }
                }

                // FINAL ALLOWANCE SUMMARY

                Log::info('FINAL PAYROLL ALLOWANCE SUMMARY', [

                    'employee_id' => $employee->id,

                    'total_allowances' => $totalAllowances,

                    'allowance_records' => $allowanceRecords,

                ]);

                // GROSS INCLUDING ALLOWANCES

                $grossWithAllowances =

                    $grossBase

                    + $paidLeavePay

                    + $totalAllowances

                    + $totalNightDiff;

                // GET EMPLOYEE BENEFITS

                $benefits = DB::table('employee_benefit')

                    ->join(

                        'benefit_types',

                        'employee_benefit.benefit_type_id',

                        '=',

                        'benefit_types.id'

                    )

                    ->where(

                        'employee_benefit.employee_id',

                        $employee->id

                    )

                    ->where('benefit_types.is_active', 1)

                    ->where('benefit_types.is_archived', 0)

                    ->select(

                        'benefit_types.id as benefit_type_id',

                        'benefit_types.benefit_name',

                        'employee_benefit.amount'

                    )

                    ->get();

                // BENEFIT DEDUCTIONS

                $totalBenefitDeductions = 0;

                $benefitRecords = [];

                foreach ($benefits as $benefit) {

                    $deductionAmount = $benefit->amount / 2;

                    $totalBenefitDeductions += $deductionAmount;

                    $benefitRecords[] = [

                        'benefit_type_id' => $benefit->benefit_type_id,

                        'amount' => $deductionAmount,

                    ];
                }

                // LATE DEDUCTIONS

                $totalLateDeductions = Attendance::where(

                    'employee_id',

                    $employee->id

                )

                    ->whereIn('status', [

                        'Present',

                        'Late',

                    ])

                    ->where(function ($query) use ($cutoffStart, $cutoffEnd) {

                        $query->whereBetween(

                            DB::raw('DATE(clock_in)'),

                            [

                                $cutoffStart->toDateString(),

                                $cutoffEnd->toDateString(),

                            ]

                        )

                            ->orWhereBetween(

                                DB::raw('DATE(clock_out)'),

                                [

                                    $cutoffStart->toDateString(),

                                    $cutoffEnd->toDateString(),

                                ]

                            );
                    })

                    ->sum('late_deduction');

                // GET ACTIVE LOANS

                $loans = Loan::where(

                    'employee_id',

                    $employee->id

                )

                    ->where('is_archived', 0)

                    ->whereIn('status', [

                        'active',

                        'Active',

                    ])

                    ->get();

                // LOAN DEDUCTIONS

                $totalLoanDeductions = 0;

                $loanRecords = [];

                foreach ($loans as $loan) {

                    $loanDeduction = $loan->monthly_amortization / 2;

                    if (

                        isset($loan->remaining_balance) &&

                        $loan->remaining_balance !== null

                    ) {

                        $loanDeduction = min(

                            $loanDeduction,

                            $loan->remaining_balance

                        );
                    }

                    if ($loanDeduction <= 0) {

                        continue;
                    }

                    $totalLoanDeductions += $loanDeduction;

                    $loanRecords[] = [

                        'loan' => $loan,

                        'amount' => $loanDeduction,

                    ];
                }

                // TOTAL DEDUCTIONS

                $totalDeductions =

                    $totalBenefitDeductions

                    + $totalLoanDeductions

                    + $totalLateDeductions;

                // NET PAY

                $netPay =

                    $grossWithAllowances

                    - $totalDeductions;

                // CREATE PAYROLL RECORD

                $payrollRecord = PayrollRecord::updateOrCreate([
                    'payroll_period_id' => $payrollPeriod->id,
                    'employee_id' => $employee->id,
                ], [

                    'is_archived' => 0,
                    'daily_rate' => $daily,

                    'days_worked' => $paidDays,

                    'present_days' => $presentDays,

                    'overtime_hours' => $overtime,

                    'absences' => $absences,

                    'holiday_pay' => $holidayPay,

                    'night_diff_pay' => $totalNightDiff,

                    'gross_base' => $grossBase,

                    'leave_pay' => $paidLeavePay,

                    'gross_pay' => $grossWithAllowances,

                    'total_allowances' => $totalAllowances,

                    'total_loan_deductions' => $totalLoanDeductions,

                    'total_late_deductions' => $totalLateDeductions,

                    'total_deductions' => $totalDeductions,

                    'net_pay' => $netPay,

                    'remarks' => $employeeInput['remarks'] ?? null,

                ]);

                // DEBUG: PAYROLL RECORD CREATED

                Log::info('PAYROLL RECORD CREATED', [

                    'employee_id' => $employee->id,

                    'payroll_record_id' => $payrollRecord->id,

                    'days_worked' => $paidDays,

                    'present_days' => $presentDays,

                    'paid_leave_days' => $paidLeaveDays,

                    'absences' => $absences,

                    'total_allowances' => $totalAllowances,

                    'gross_pay' => $grossWithAllowances,

                    'net_pay' => $netPay,

                ]);

                // SAVE BENEFIT DEDUCTIONS

                foreach ($benefitRecords as $benefitRecord) {

                    PayrollDeduction::create([

                        'payroll_record_id' => $payrollRecord->id,

                        'benefit_type_id' => $benefitRecord['benefit_type_id'],

                        'deduction_amount' => $benefitRecord['amount'],

                    ]);
                }

                // SAVE LOAN DEDUCTIONS + UPDATE BALANCE

                foreach ($loanRecords as $loanRecord) {

                    $loan = $loanRecord['loan'];

                    $deductionAmount = $loanRecord['amount'];

                    PayrollDeduction::create([

                        'payroll_record_id' => $payrollRecord->id,

                        'loan_id' => $loan->id,

                        'deduction_amount' => $deductionAmount,

                    ]);

                    if (

                        isset($loan->remaining_balance) &&

                        $loan->remaining_balance !== null

                    ) {

                        $newBalance =

                            $loan->remaining_balance - $deductionAmount;

                        if ($newBalance <= 0) {

                            $loan->remaining_balance = 0;

                            $loan->status = 'paid';
                        } else {

                            $loan->remaining_balance = $newBalance;
                        }

                        $loan->save();
                    }
                }

                // SAVE ALLOWANCES

                foreach ($allowanceRecords as $allowanceRecord) {

                    $savedAllowance = PayrollAllowance::create([

                        'payroll_record_id' => $payrollRecord->id,

                        'allowance_type_id' => $allowanceRecord['allowance_type_id'],

                        'allowance_amount' => $allowanceRecord['amount'],

                    ]);

                    Log::info('PAYROLL ALLOWANCE SAVED', [

                        'employee_id' => $employee->id,

                        'payroll_record_id' => $payrollRecord->id,

                        'payroll_allowance_id' => $savedAllowance->id,

                        'allowance_type_id' => $savedAllowance->allowance_type_id,

                        'allowance_amount' => $savedAllowance->allowance_amount,

                    ]);
                }

                // VERIFY PERFECT ATTENDANCE IN SAVED RECORDS

                $savedPerfectAttendance = PayrollAllowance::where(

                    'payroll_record_id',

                    $payrollRecord->id

                )

                    ->where('allowance_type_id', 12)

                    ->first();

                Log::info('PERFECT ATTENDANCE SAVE VERIFICATION', [

                    'employee_id' => $employee->id,

                    'payroll_record_id' => $payrollRecord->id,

                    'perfect_attendance_saved' => $savedPerfectAttendance !== null,

                    'saved_amount' => $savedPerfectAttendance->allowance_amount ?? 0,

                ]);
            }

            // COMMIT

            DB::commit();

            // RESPONSE

            return response()->json([

                'isSuccess' => true,

                'message' => 'Payroll period and employee payroll records updated successfully.',

                'data' => $payrollPeriod,

            ], 200);
        } catch (Exception $e) {

            // ROLLBACK

            DB::rollBack();

            Log::error('PAYROLL PERIOD UPDATE FAILED', [

                'message' => $e->getMessage(),

                'file' => $e->getFile(),

                'line' => $e->getLine(),

            ]);

            return response()->json([

                'isSuccess' => false,

                'message' => 'Failed to update payroll period.',

                'error' => $e->getMessage(),

            ], 500);
        }
    }


    /**
     * Get list of active employees for payroll generation
     */



    public function getEmployees(Request $request)
    {
        try {
            $request->validate([
                'cutoff_start_date' => 'nullable|date',
                'cutoff_end_date' => 'nullable|date|after_or_equal:cutoff_start_date',
            ]);

            /*
        |--------------------------------------------------------------------------
        | CUTOFF DATES
        |--------------------------------------------------------------------------
        */

            $start = $request->cutoff_start_date
                ? Carbon::parse($request->cutoff_start_date)->startOfDay()
                : null;

            $end = $request->cutoff_end_date
                ? Carbon::parse($request->cutoff_end_date)->endOfDay()
                : null;

            /*
        |--------------------------------------------------------------------------
        | GET HOLIDAYS
        |--------------------------------------------------------------------------
        */

            $holidays = collect();

            if ($start && $end) {
                $holidays = Holiday::with('holidayType')
                    ->whereBetween('holiday_date', [
                        $start->toDateString(),
                        $end->toDateString()
                    ])
                    ->where('is_archived', 0)
                    ->get()
                    ->keyBy(function ($holiday) {
                        return Carbon::parse($holiday->holiday_date)->toDateString();
                    });
            }

            /*
        |--------------------------------------------------------------------------
        | CALCULATE TOTAL WORKING DAYS
        |--------------------------------------------------------------------------
        | Weekdays only. All holidays are excluded.
        |--------------------------------------------------------------------------
        */

            $totalWorkingDays = 0;

            if ($start && $end) {
                $period = CarbonPeriod::create(
                    $start->copy()->startOfDay(),
                    $end->copy()->startOfDay()
                );

                foreach ($period as $date) {
                    if ($date->isWeekend()) {
                        continue;
                    }

                    $dateString = $date->toDateString();

                    if ($holidays->has($dateString)) {
                        continue;
                    }

                    $totalWorkingDays++;
                }
            }

            /*
        |--------------------------------------------------------------------------
        | GET ACTIVE EMPLOYEES
        |--------------------------------------------------------------------------
        */

            $employees = Employee::with([
                'department:id,department_name',
                'position:id,position_name'
            ])
                ->where('is_active', 1)
                ->where('is_archived', 0)
                ->get();

            /*
        |--------------------------------------------------------------------------
        | GET ATTENDANCE
        |--------------------------------------------------------------------------
        */

            $attendanceData = collect();

            if ($start && $end) {
                $attendanceData = DB::table('attendances')
                    ->whereIn('status', [
                        'Present',
                        'Late'
                    ])
                    ->where(function ($query) use ($start, $end) {
                        $query->whereBetween(
                            'clock_in',
                            [$start, $end]
                        )
                            ->orWhereBetween(
                                'clock_out',
                                [$start, $end]
                            );
                    })
                    ->select(
                        'employee_id',
                        DB::raw('DATE(COALESCE(clock_in, clock_out)) as work_date')
                    )
                    ->get()
                    ->groupBy('employee_id');
            }

            /*
        |--------------------------------------------------------------------------
        | GET APPROVED LEAVES
        |--------------------------------------------------------------------------
        | All approved leaves are paid.
        |--------------------------------------------------------------------------
        */

            $leaveData = collect();

            if ($start && $end) {
                $leaveData = DB::table('leaves')
                    ->where('status', 'Approved')
                    ->where('is_archived', 0)
                    ->where(function ($query) use ($start, $end) {

                        $query->whereBetween('start_date', [
                            $start->toDateString(),
                            $end->toDateString()
                        ])
                            ->orWhereBetween('end_date', [
                                $start->toDateString(),
                                $end->toDateString()
                            ])
                            ->orWhere(function ($q) use ($start, $end) {
                                $q->where(
                                    'start_date',
                                    '<=',
                                    $start->toDateString()
                                )
                                    ->where(
                                        'end_date',
                                        '>=',
                                        $end->toDateString()
                                    );
                            });
                    })
                    ->select(
                        'employee_id',
                        'start_date',
                        'end_date',
                        'total_days'
                    )
                    ->get()
                    ->groupBy('employee_id');
            }

            /*
        |--------------------------------------------------------------------------
        | BUILD EMPLOYEE DATA
        |--------------------------------------------------------------------------
        */

            $employeeData = $employees->map(
                function ($employee) use (
                    $attendanceData,
                    $leaveData,
                    $holidays,
                    $totalWorkingDays,
                    $start,
                    $end
                ) {

                    /*
                |--------------------------------------------------------------------------
                | DATE COLLECTIONS
                |--------------------------------------------------------------------------
                */

                    $actualWorkedDates = collect();
                    $paidLeaveDates = collect();

                    $usHolidayPresentDays = 0;
                    $phHolidayWorkedDays = 0;

                    /*
                |--------------------------------------------------------------------------
                | PROCESS ATTENDANCE
                |--------------------------------------------------------------------------
                */

                    $employeeAttendance = $attendanceData->get(
                        $employee->id,
                        collect()
                    );

                    foreach ($employeeAttendance as $attendance) {

                        $workDate = Carbon::parse($attendance->work_date);

                        if (
                            $start &&
                            $workDate->lt($start->copy()->startOfDay())
                        ) {
                            continue;
                        }

                        if (
                            $end &&
                            $workDate->gt($end->copy()->endOfDay())
                        ) {
                            continue;
                        }

                        // Ignore weekends
                        if ($workDate->isWeekend()) {
                            continue;
                        }

                        $dateString = $workDate->toDateString();

                        /*
                    |--------------------------------------------------------------------------
                    | HOLIDAY ATTENDANCE
                    |--------------------------------------------------------------------------
                    */

                        if ($holidays->has($dateString)) {

                            $holiday = $holidays->get($dateString);

                            // US Holiday: Present but unpaid
                            if (
                                $holiday->holidayType &&
                                strtoupper(
                                    $holiday->holidayType->country ?? ''
                                ) === 'US'
                            ) {
                                $usHolidayPresentDays++;
                                continue;
                            }

                            // PH Holiday: Actually worked
                            $phHolidayWorkedDays++;
                            continue;
                        }

                        /*
                    |--------------------------------------------------------------------------
                    | NORMAL WORK DAY
                    |--------------------------------------------------------------------------
                    */

                        $actualWorkedDates->push($dateString);
                    }

                    /*
                |--------------------------------------------------------------------------
                | PROCESS APPROVED PAID LEAVES
                |--------------------------------------------------------------------------
                */

                    $employeeLeaves = $leaveData->get(
                        $employee->id,
                        collect()
                    );

                    foreach ($employeeLeaves as $leave) {

                        $leaveStart = Carbon::parse($leave->start_date)->startOfDay();
                        $leaveEnd = Carbon::parse($leave->end_date)->startOfDay();

                        // Limit leave to cutoff
                        if (
                            $start &&
                            $leaveStart->lt($start->copy()->startOfDay())
                        ) {
                            $leaveStart = $start->copy()->startOfDay();
                        }

                        if (
                            $end &&
                            $leaveEnd->gt($end->copy()->startOfDay())
                        ) {
                            $leaveEnd = $end->copy()->startOfDay();
                        }

                        if ($leaveStart->gt($leaveEnd)) {
                            continue;
                        }

                        $leavePeriod = CarbonPeriod::create(
                            $leaveStart,
                            $leaveEnd
                        );

                        foreach ($leavePeriod as $leaveDate) {

                            // Weekend leave is not a working day
                            if ($leaveDate->isWeekend()) {
                                continue;
                            }

                            $dateString = $leaveDate->toDateString();

                            // Do not count holidays as leave days
                            if ($holidays->has($dateString)) {
                                continue;
                            }

                            // Do not double-count attendance and leave
                            if ($actualWorkedDates->contains($dateString)) {
                                continue;
                            }

                            // Approved leave counts as present, not worked
                            $paidLeaveDates->push($dateString);
                        }
                    }

                    /*
                |--------------------------------------------------------------------------
                | REMOVE DUPLICATES
                |--------------------------------------------------------------------------
                */

                    $actualWorkedDates = $actualWorkedDates
                        ->unique()
                        ->values();

                    $paidLeaveDates = $paidLeaveDates
                        ->unique()
                        ->values();

                    /*
                |--------------------------------------------------------------------------
                | DAY COUNTS
                |--------------------------------------------------------------------------
                */

                    $actualWorkedDays = $actualWorkedDates->count();

                    $paidLeaveDays = $paidLeaveDates->count();

                    /*
                |--------------------------------------------------------------------------
                | DAYS WORKED
                |--------------------------------------------------------------------------
                | Actual work only, including PH holidays actually worked.
                | Approved leave is NOT included.
                |--------------------------------------------------------------------------
                */

                    $displayDaysWorked =
                        $actualWorkedDays + $phHolidayWorkedDays;

                    /*
                |--------------------------------------------------------------------------
                | PRESENT DAYS
                |--------------------------------------------------------------------------
                | Actual work + approved leave + US holiday attendance.
                |--------------------------------------------------------------------------
                */

                    $presentDays =
                        $displayDaysWorked
                        + $paidLeaveDays
                        + $usHolidayPresentDays;

                    /*
                |--------------------------------------------------------------------------
                | ABSENCES
                |--------------------------------------------------------------------------
                | Approved leave does not count as absence.
                | Holidays are already excluded from totalWorkingDays.
                |--------------------------------------------------------------------------
                */

                    $absences = max(
                        $totalWorkingDays
                            - $actualWorkedDays
                            - $paidLeaveDays,
                        0
                    );

                    /*
                |--------------------------------------------------------------------------
                | RETURN EMPLOYEE DATA
                |--------------------------------------------------------------------------
                */

                    return [
                        'id' => $employee->id,

                        'employee_id' => $employee->employee_id,

                        'first_name' => $employee->first_name,

                        'last_name' => $employee->last_name,

                        'department' => $employee->department,

                        'position' => $employee->position,

                        'base_salary' => $employee->base_salary,

                        // Actual days worked, excluding approved leave
                        'days_worked' => $displayDaysWorked,

                        // Actual worked days plus approved leave and US holiday attendance
                        'present_days' => $presentDays,

                        // Actual physical attendance on normal working days
                        'actual_worked_days' => $actualWorkedDays,

                        // Approved paid leave
                        'paid_leave_days' => $paidLeaveDays,

                        // PH holiday actually worked
                        'ph_holiday_worked_days' => $phHolidayWorkedDays,

                        // US holiday attendance
                        'us_holiday_present_days' => $usHolidayPresentDays,

                        // Final absence count
                        'absences' => $absences,
                    ];
                }
            );

            /*
        |--------------------------------------------------------------------------
        | RESPONSE
        |--------------------------------------------------------------------------
        */

            return response()->json([
                'isSuccess' => true,
                'message' => 'Employees retrieved successfully.',
                'employees' => $employeeData,
                'summary' => [
                    'total_working_days' => $totalWorkingDays,
                ],
            ], 200);
        } catch (\Exception $e) {

            return response()->json([
                'isSuccess' => false,
                'message' => 'Failed to retrieve employees.',
                'error' => $e->getMessage(),
            ], 500);
        }
    }










    /**
     * Get all payroll periods with their records
     */
    public function getPayrollPeriods()
    {
        try {

            $periods = PayrollPeriod::with([

                'payrollRecords.employee:id,first_name,last_name,department_id,position_id',

                'payrollRecords.employee.department:id,department_name',

                'payrollRecords.employee.position:id,position_name'

            ])
                ->orderBy('created_at', 'desc')
                ->where('is_archived', false)
                ->get();


            return response()->json([

                'isSuccess' => true,

                'payrolls' => $periods,

            ]);
        } catch (\Exception $e) {

            return response()->json([

                'isSuccess' => false,

                'message' =>
                'Failed to fetch payroll periods.',

                'error' =>
                $e->getMessage(),

            ], 500);
        }
    }




    /**
     * Get payroll periods for the logged-in user
     */
    public function getMyPayrollPeriods()
    {
        try {
            $user = auth()->user();

            if (!$user) {
                return response()->json([
                    'isSuccess' => false,
                    'message'   => 'Unauthorized access.',
                ], 401);
            }

            //  Fetch periods that have payroll records for the logged-in user
            $periods = PayrollPeriod::whereHas('payrollRecords', function ($query) use ($user) {
                $query->where('employee_id', $user->id)
                    ->where('is_archived', false);
            })
                ->with([
                    'payrollRecords' => function ($query) use ($user) {
                        $query->where('employee_id', $user->id)
                            ->select('id', 'payroll_period_id', 'employee_id', 'gross_pay', 'total_deductions', 'net_pay', 'remarks');
                    },
                    'payrollRecords.employee:id,first_name,last_name,department_id,position_id',
                    'payrollRecords.employee.department:id,department_name',
                    'payrollRecords.employee.position:id,position_name'
                ])
                ->orderByDesc('created_at')
                ->get();

            return response()->json([
                'isSuccess' => true,
                'periods'   => $periods,
            ]);
        } catch (\Exception $e) {
            Log::error('Error fetching user payroll periods: ' . $e->getMessage());

            return response()->json([
                'isSuccess' => false,
                'message'   => 'Failed to fetch payroll periods.',
                'error'     => $e->getMessage(),
            ], 500);
        }
    }




    /**
     *  Get payroll details by period
     */

    public function getPayrollDetails(Request $request, $id)
    {
        try {

            /*
        |--------------------------------------------------------------------------
        | Get Payroll Period
        |--------------------------------------------------------------------------
        */
            $payrollPeriod = PayrollPeriod::where('id', $id)
                ->where('is_archived', false)
                ->first();

            if (!$payrollPeriod) {
                return response()->json([
                    'isSuccess' => false,
                    'message' => 'Payroll period not found.',
                ], 404);
            }

            $perPage = $request->input('per_page', 5);
            $search = $request->input('search');

            /*
        |--------------------------------------------------------------------------
        | Payroll Records
        |--------------------------------------------------------------------------
        */
            $query = PayrollRecord::with([
                'employee:id,employee_id,first_name,last_name,email,department_id,position_id,base_salary',

                'employee.department:id,department_name',

                'employee.position:id,position_name',

                'employee.leaves' => function ($q) use ($payrollPeriod) {

                    $q->where('status', 'Approved')
                        ->where('is_archived', false)

                        /*
                    |--------------------------------------------------------------------------
                    | Get leaves that overlap this payroll period
                    |--------------------------------------------------------------------------
                    */
                        ->where('start_date', '<=', $payrollPeriod->cutoff_end_date)
                        ->where('end_date', '>=', $payrollPeriod->cutoff_start_date);
                },

                'employee.leaves.leaveType:id,leave_name',

                'deductions.benefitType:id,benefit_name',

                'deductions.loan.loanType:id,type_name',

                'allowances.allowanceType:id,type_name',
            ])
                ->where('payroll_period_id', $id)
                ->where('is_archived', false);

            /*
        |--------------------------------------------------------------------------
        | Search Employee
        |--------------------------------------------------------------------------
        */
            if (!empty($search)) {

                $query->whereHas('employee', function ($q) use ($search) {

                    $q->where(function ($employeeQuery) use ($search) {

                        $employeeQuery
                            ->where('first_name', 'like', "%{$search}%")
                            ->orWhere('last_name', 'like', "%{$search}%")
                            ->orWhere('employee_id', 'like', "%{$search}%")
                            ->orWhere('email', 'like', "%{$search}%");
                    });
                });
            }

            /*
        |--------------------------------------------------------------------------
        | Summary
        |--------------------------------------------------------------------------
        */
            $totalsQuery = clone $query;

            $summary = [
                'total_gross_base' => number_format(
                    $totalsQuery->sum('gross_base'),
                    2
                ),

                'total_allowances' => number_format(
                    $totalsQuery->sum('total_allowances'),
                    2
                ),

                'total_overtime_hours' => number_format(
                    $totalsQuery->sum('overtime_hours'),
                    2
                ),

                'total_night_diff_pay' => number_format(
                    $totalsQuery->sum('night_diff_pay'),
                    2
                ),

                'total_holiday_pay' => number_format(
                    $totalsQuery->sum('holiday_pay'),
                    2
                ),

                'total_loan_deductions' => number_format(
                    $totalsQuery->sum('total_loan_deductions'),
                    2
                ),

                'total_late_deductions' => number_format(
                    $totalsQuery->sum('total_late_deductions'),
                    2
                ),

                'total_deductions' => number_format(
                    $totalsQuery->sum('total_deductions'),
                    2
                ),

                'total_gross' => number_format(
                    $totalsQuery->sum('gross_pay'),
                    2
                ),

                'total_net' => number_format(
                    $totalsQuery->sum('net_pay'),
                    2
                ),
            ];

            /*
        |--------------------------------------------------------------------------
        | Pagination
        |--------------------------------------------------------------------------
        */
            $payrollDetails = $query
                ->orderBy('id', 'desc')
                ->paginate($perPage);

            /*
        |--------------------------------------------------------------------------
        | Format Payroll Details
        |--------------------------------------------------------------------------
        */
            $data = collect($payrollDetails->items())->map(function ($record) use ($payrollPeriod) {

                $leaves = $record->employee?->leaves ?? collect();

                /*
            |--------------------------------------------------------------------------
            | Calculate leave days that actually fall inside
            | the payroll cutoff.
            |--------------------------------------------------------------------------
            */
                $leaveItems = $leaves->map(function ($leave) use ($payrollPeriod) {

                    $leaveStart = \Carbon\Carbon::parse($leave->start_date);
                    $leaveEnd = \Carbon\Carbon::parse($leave->end_date);

                    $cutoffStart = \Carbon\Carbon::parse(
                        $payrollPeriod->cutoff_start_date
                    );

                    $cutoffEnd = \Carbon\Carbon::parse(
                        $payrollPeriod->cutoff_end_date
                    );

                    /*
                |--------------------------------------------------------------------------
                | Get the overlapping date range
                |--------------------------------------------------------------------------
                */
                    $effectiveStart = $leaveStart->greaterThan($cutoffStart)
                        ? $leaveStart
                        : $cutoffStart;

                    $effectiveEnd = $leaveEnd->lessThan($cutoffEnd)
                        ? $leaveEnd
                        : $cutoffEnd;

                    /*
                |--------------------------------------------------------------------------
                | Calculate days within payroll period
                |--------------------------------------------------------------------------
                */
                    $daysInPayroll = 0;

                    if ($effectiveStart->lessThanOrEqualTo($effectiveEnd)) {
                        $daysInPayroll =
                            $effectiveStart->diffInDays($effectiveEnd) + 1;
                    }

                    return [
                        'id' => $leave->id,

                        'leave_type_id' =>
                        $leave->leave_type_id,

                        'leave_type' =>
                        $leave->leaveType?->leave_name,

                        'start_date' =>
                        $leave->start_date,

                        'end_date' =>
                        $leave->end_date,

                        'total_days' =>
                        $leave->total_days,

                        'days_in_payroll_period' =>
                        $daysInPayroll,

                        'reason' =>
                        $leave->reason,

                        'status' =>
                        $leave->status,

                        'is_paid' =>
                        (bool) $leave->is_paid,
                    ];
                });

                /*
            |--------------------------------------------------------------------------
            | Paid / Unpaid Leave Totals
            |--------------------------------------------------------------------------
            */
                $paidLeaveDays = $leaveItems
                    ->where('is_paid', true)
                    ->sum('days_in_payroll_period');

                $unpaidLeaveDays = $leaveItems
                    ->where('is_paid', false)
                    ->sum('days_in_payroll_period');

                $totalLeaveDays = $leaveItems
                    ->sum('days_in_payroll_period');

                return [

                    /*
                |--------------------------------------------------------------------------
                | Payroll Record
                |--------------------------------------------------------------------------
                */
                    'id' => $record->id,

                    /*
                |--------------------------------------------------------------------------
                | Employee
                |--------------------------------------------------------------------------
                */
                    'employee' => [
                        'id' =>
                        $record->employee?->id,

                        'employee_id' =>
                        $record->employee?->employee_id,

                        'first_name' =>
                        $record->employee?->first_name,

                        'last_name' =>
                        $record->employee?->last_name,

                        'email' =>
                        $record->employee?->email,

                        'department' =>
                        $record->employee?->department?->department_name,

                        'position' =>
                        $record->employee?->position?->position_name,

                        'base_salary' =>
                        $record->employee?->base_salary,
                    ],

                    /*
                |--------------------------------------------------------------------------
                | Attendance
                |--------------------------------------------------------------------------
                */
                    'attendance' => [
                        'daily_rate' =>
                        $record->daily_rate,

                        'days_worked' =>
                        $record->days_worked,

                        'absences' =>
                        $record->absences,

                        'total_late_minutes' =>
                        $record->total_late_minutes,

                        'overtime_hours' =>
                        $record->overtime_hours,
                    ],

                    /*
                |--------------------------------------------------------------------------
                | Leave
                |--------------------------------------------------------------------------
                */
                    'leave' => [
                        'total_days' =>
                        $totalLeaveDays,

                        'paid_days' =>
                        $paidLeaveDays,

                        'unpaid_days' =>
                        $unpaidLeaveDays,

                        'items' =>
                        $leaveItems->values(),
                    ],

                    /*
                |--------------------------------------------------------------------------
                | Earnings
                |--------------------------------------------------------------------------
                */
                    'earnings' => [
                        'gross_base' =>
                        $record->gross_base,

                        'total_allowances' =>
                        $record->total_allowances,

                        'overtime_hours' =>
                        $record->overtime_hours,

                        'night_diff_pay' =>
                        $record->night_diff_pay,

                        'holiday_pay' =>
                        $record->holiday_pay,

                        'gross_pay' =>
                        $record->gross_pay,
                    ],

                    /*
                |--------------------------------------------------------------------------
                | Deductions
                |--------------------------------------------------------------------------
                */
                    'deductions' => [
                        'total_loan_deductions' =>
                        $record->total_loan_deductions,

                        'total_late_deductions' =>
                        $record->total_late_deductions,

                        'total_deductions' =>
                        $record->total_deductions,

                        'benefits' =>
                        $record->deductions
                            ->whereNotNull('benefit_type_id')
                            ->values(),

                        'loans' =>
                        $record->deductions
                            ->whereNotNull('loan_id')
                            ->values(),
                    ],

                    /*
                |--------------------------------------------------------------------------
                | Allowances
                |--------------------------------------------------------------------------
                */
                    'allowances' => [
                        'total' =>
                        $record->total_allowances,

                        'items' =>
                        $record->allowances,
                    ],

                    /*
                |--------------------------------------------------------------------------
                | Final Payroll
                |--------------------------------------------------------------------------
                */
                    'payroll' => [
                        'gross_pay' =>
                        $record->gross_pay,

                        'total_deductions' =>
                        $record->total_deductions,

                        'net_pay' =>
                        $record->net_pay,
                    ],

                    /*
                |--------------------------------------------------------------------------
                | Remarks
                |--------------------------------------------------------------------------
                */
                    'remarks' =>
                    $record->remarks,
                ];
            });

            /*
        |--------------------------------------------------------------------------
        | Response
        |--------------------------------------------------------------------------
        */
            return response()->json([
                'isSuccess' => true,

                'message' =>
                'Payroll details retrieved successfully.',

                'payroll_period' => [
                    'id' =>
                    $payrollPeriod->id,

                    'period_name' =>
                    $payrollPeriod->period_name,

                    'pay_date' =>
                    $payrollPeriod->pay_date,

                    'cutoff_start_date' =>
                    $payrollPeriod->cutoff_start_date,

                    'cutoff_end_date' =>
                    $payrollPeriod->cutoff_end_date,

                    'status' =>
                    $payrollPeriod->status,
                ],

                'payrolldetails' =>
                $data,

                'pagination' => [
                    'current_page' =>
                    $payrollDetails->currentPage(),

                    'per_page' =>
                    $payrollDetails->perPage(),

                    'total' =>
                    $payrollDetails->total(),

                    'last_page' =>
                    $payrollDetails->lastPage(),
                ],

                'summary' =>
                $summary,
            ]);
        } catch (\Exception $e) {

            Log::error(
                'Error fetching payroll details: ' . $e->getMessage(),
                [
                    'payroll_period_id' => $id,
                    'trace' => $e->getTraceAsString(),
                ]
            );

            return response()->json([
                'isSuccess' => false,

                'message' =>
                'Failed to retrieve payroll details.',

                'error' =>
                $e->getMessage(),
            ], 500);
        }
    }




    public function getMyPayrollDetails(Request $request, $id)
    {
        try {
            $user = auth()->user();

            $perPage = $request->input('per_page', 5);
            $search  = $request->input('search');

            $query = PayrollRecord::with([
                'employee:id,employee_id,first_name,last_name,email,department_id,position_id,base_salary',
                'employee.department:id,department_name',
                'employee.position:id,position_name',
                'deductions.benefitType:id,benefit_name',
                'deductions.loan.loanType:id,type_name',
                'allowances.allowanceType:id,type_name',
                'payrollPeriod:id,period_name,cutoff_start_date,cutoff_end_date,pay_date'
            ])
                ->where('payroll_period_id', $id)
                ->where('employee_id', $user->id)

                ->where('is_archived', false);

            if ($search) {
                $query->whereHas('payrollPeriod', function ($q) use ($search) {
                    $q->where('period_name', 'like', "%{$search}%");
                });
            }

            //  Clone query for totals
            $totalsQuery = clone $query;

            //  Compute summary for user’s record(s)
            $summary = [
                'total_gross'      => number_format($totalsQuery->sum('gross_pay'), 2),
                'total_deductions' => number_format($totalsQuery->sum('total_deductions'), 2),
                'total_net'        => number_format($totalsQuery->sum('net_pay'), 2),
            ];

            // Paginate (usually just one record per period per user, but still for consistency)
            $details = $query->paginate($perPage);

            return response()->json([
                'isSuccess' => true,
                'payrolldetails' => $details->items(),
                'pagination' => [
                    'current_page' => $details->currentPage(),
                    'per_page'     => $details->perPage(),
                    'total'        => $details->total(),
                    'last_page'    => $details->lastPage(),
                ],
                'summary' => $summary,
            ]);
        } catch (\Exception $e) {
            Log::error('Error fetching user payroll details: ' . $e->getMessage());

            return response()->json([
                'isSuccess' => false,
                'message'   => 'Failed to fetch payroll details.',
                'error'     => $e->getMessage(),
            ], 500);
        }
    }



    public function getMyPayrollRecords(Request $request)
    {
        try {
            $user = auth()->user();

            if (!$user) {
                return response()->json([
                    'isSuccess' => false,
                    'message' => 'Unauthorized.',
                ], 403);
            }

            $employeeId = $user->id; // employee primary key


            $perPage = $request->input('per_page', 12);
            $search  = $request->input('search');

            $query = PayrollRecord::with([
                'payrollPeriod:id,period_name,pay_date,cutoff_start_date,cutoff_end_date',
                'employee:id,base_salary',
                'allowances.allowanceType:id,type_name',
                'deductions.benefitType:id,benefit_name',
                'deductions.loan.loanType:id,type_name',
            ])
                ->where('employee_id', $employeeId)
                ->where('is_archived', false)
                ->whereHas('payrollPeriod', function ($q) {
                    $q->where('status', 'processed');
                })
                ->orderByDesc('created_at');


            if ($search) {
                $query->whereHas('payrollPeriod', function ($q) use ($search) {
                    $q->where('period_name', 'like', "%{$search}%");
                });
            }

            $records = $query->paginate($perPage);

            $data = $records->map(function ($record) {
                $allowances = $record->allowances->map(fn($a) => [
                    'allowance_type'   => $a->allowanceType->type_name ?? 'Other Allowance',
                    'allowance_amount' => number_format($a->allowance_amount, 2),
                ]);

                $deductions = $record->deductions->map(function ($ded) {
                    if ($ded->loan_id) {
                        return [
                            'deduction_type'   => 'Loan Payment',
                            'loan_name'        => $ded->loan->loanType->type_name ?? 'Loan',
                            'deduction_amount' => number_format($ded->deduction_amount, 2),
                        ];
                    } elseif ($ded->benefit_type_id) {
                        return [
                            'deduction_type'   => $ded->benefitType->benefit_name ?? 'Other Deduction',
                            'deduction_amount' => number_format($ded->deduction_amount, 2),
                        ];
                    }
                    return [
                        'deduction_type'   => $ded->deduction_name ?? 'Other Deduction',
                        'deduction_amount' => number_format($ded->deduction_amount, 2),
                    ];
                });

                return [
                    'record_id'              => $record->id,
                    'remarks'                => $record->remarks,
                    'period'                 => $record->payrollPeriod->period_name ?? 'N/A',
                    'period_range'           => ($record->payrollPeriod->cutoff_start_date ?? '') . ' - ' . ($record->payrollPeriod->cutoff_end_date ?? ''),

                    'daily_rate'             => number_format($record->daily_rate, 2),
                    'days_worked'            => $record->days_worked,
                    'overtime_hours'         => $record->overtime_hours,
                    'absences'               => $record->absences,

                    'gross_base'             => number_format($record->gross_base, 2),
                    'gross_pay'              => number_format($record->gross_pay, 2),
                    'night_diff_pay'         => number_format($record->night_diff_pay, 2),

                    'total_allowances'       => number_format($record->total_allowances ?? 0, 2),
                    'total_loan_deductions'  => number_format($record->total_loan_deductions ?? 0, 2),
                    'total_late_deductions'  => number_format($record->total_late_deductions ?? 0, 2),
                    'total_deductions'       => number_format($record->total_deductions, 2),

                    'net_pay'                => number_format($record->net_pay, 2),
                    'generated_at'           => $record->created_at->format('F d, Y'),

                    'allowances'             => $allowances,
                    'deductions'             => $deductions,

                    'basic_salary'           => number_format($record->employee->base_salary ?? 0, 2),
                ];
            });

            return response()->json([
                'isSuccess' => true,
                'message'   => 'Employee payroll records retrieved successfully.',
                'data'      => $data,
                'pagination' => [
                    'total'         => $records->total(),
                    'per_page'      => $records->perPage(),
                    'current_page'  => $records->currentPage(),
                    'last_page'     => $records->lastPage(),
                ],
            ]);
        } catch (\Exception $e) {
            Log::error('Error fetching employee payroll records: ' . $e->getMessage());

            return response()->json([
                'isSuccess' => false,
                'message'   => 'Failed to fetch payroll records.',
                'error'     => $e->getMessage(),
            ], 500);
        }
    }





    /**
     *  Get individual employee payslip
     */
    public function getPayslip($recordId)
    {
        try {

            /*
        |--------------------------------------------------------------------------
        | GET PAYROLL RECORD
        |--------------------------------------------------------------------------
        */

            $record = PayrollRecord::with([
                'employee',
                'deductions.benefitType',
                'deductions.loan.loanType',
                'allowances.allowanceType',
                'payrollPeriod',
            ])
                ->where('id', $recordId)
                ->where('is_archived', 0)
                ->first();

            if (!$record) {
                return response()->json([
                    'isSuccess' => false,
                    'message' => 'Payroll record not found.',
                ], 404);
            }

            /*
        |--------------------------------------------------------------------------
        | PAYROLL PERIOD
        |--------------------------------------------------------------------------
        */

            $payrollPeriod = $record->payrollPeriod;

            if (!$payrollPeriod) {
                return response()->json([
                    'isSuccess' => false,
                    'message' => 'Payroll period not found.',
                ], 404);
            }

            /*
        |--------------------------------------------------------------------------
        | CUTOFF DATES
        |--------------------------------------------------------------------------
        */

            $cutoffStart = Carbon::parse(
                $payrollPeriod->cutoff_start_date
            )->startOfDay();

            $cutoffEnd = Carbon::parse(
                $payrollPeriod->cutoff_end_date
            )->endOfDay();

            /*
        |--------------------------------------------------------------------------
        | GET HOLIDAYS
        |--------------------------------------------------------------------------
        */

            $holidays = Holiday::with('holidayType')
                ->whereBetween('holiday_date', [
                    $cutoffStart->toDateString(),
                    $cutoffEnd->toDateString(),
                ])
                ->where('is_archived', 0)
                ->get()
                ->keyBy(function ($holiday) {
                    return Carbon::parse(
                        $holiday->holiday_date
                    )->toDateString();
                });

            /*
        |--------------------------------------------------------------------------
        | SEPARATE HOLIDAY RESPONSE
        |--------------------------------------------------------------------------
        */

            $holidayRecords = $holidays
                ->map(function ($holiday) {

                    $holidayTitle =
                        $holiday->holiday_name
                        ?? $holiday->title
                        ?? $holiday->name
                        ?? (
                            $holiday->holidayType->type_name
                            ?? null
                        );

                    return [
                        'holiday_id' =>
                        $holiday->id,

                        'date' =>
                        Carbon::parse(
                            $holiday->holiday_date
                        )->toDateString(),

                        'title' =>
                        $holidayTitle,

                        'holiday_type' =>
                        $holiday->holidayType->type_name
                            ?? null,
                    ];
                })
                ->values();

            /*
        |--------------------------------------------------------------------------
        | GET PAID APPROVED LEAVES
        |--------------------------------------------------------------------------
        */

            $paidLeaves = DB::table('leaves')
                ->join(
                    'leave_types',
                    'leaves.leave_type_id',
                    '=',
                    'leave_types.id'
                )
                ->where(
                    'leaves.employee_id',
                    $record->employee_id
                )
                ->whereRaw(
                    'TRIM(LOWER(leaves.status)) = ?',
                    ['approved']
                )
                ->where('leaves.is_paid', 1)
                ->where('leaves.is_archived', 0)
                ->where('leave_types.is_archived', 0)
                ->whereDate(
                    'leaves.start_date',
                    '<=',
                    $cutoffEnd->toDateString()
                )
                ->whereDate(
                    'leaves.end_date',
                    '>=',
                    $cutoffStart->toDateString()
                )
                ->select([
                    'leaves.id',
                    'leaves.employee_id',
                    'leaves.leave_type_id',
                    'leave_types.leave_name',
                    'leaves.start_date',
                    'leaves.end_date',
                    'leaves.total_days',
                    'leaves.reason',
                    'leaves.status',
                    'leaves.is_paid',
                ])
                ->orderBy('leaves.start_date')
                ->get();

            /*
        |--------------------------------------------------------------------------
        | GET ATTENDANCE RECORDS
        |--------------------------------------------------------------------------
        */

            $attendanceRecords = Attendance::where(
                'employee_id',
                $record->employee_id
            )
                ->whereIn('status', [
                    'Present',
                    'Late',
                ])
                ->where(function ($query) use (
                    $cutoffStart,
                    $cutoffEnd
                ) {

                    $query->whereBetween(
                        DB::raw('DATE(clock_in)'),
                        [
                            $cutoffStart->toDateString(),
                            $cutoffEnd->toDateString(),
                        ]
                    )
                        ->orWhereBetween(
                            DB::raw('DATE(clock_out)'),
                            [
                                $cutoffStart->toDateString(),
                                $cutoffEnd->toDateString(),
                            ]
                        );
                })
                ->get()
                ->unique('id')
                ->values();

            /*
        |--------------------------------------------------------------------------
        | BUILD ATTENDANCE DATES
        |--------------------------------------------------------------------------
        */

            $attendanceDates = collect();

            foreach ($attendanceRecords as $attendance) {

                $attendanceDateValue =
                    $attendance->clock_in
                    ?? $attendance->clock_out;

                if (!$attendanceDateValue) {
                    continue;
                }

                $attendanceDate = Carbon::parse(
                    $attendanceDateValue
                )->startOfDay();

                if (
                    $attendanceDate->lt(
                        $cutoffStart->copy()->startOfDay()
                    )
                ) {
                    continue;
                }

                if (
                    $attendanceDate->gt(
                        $cutoffEnd->copy()->startOfDay()
                    )
                ) {
                    continue;
                }

                if ($attendanceDate->isWeekend()) {
                    continue;
                }

                $attendanceDates->push(
                    $attendanceDate->toDateString()
                );
            }

            $attendanceDates = $attendanceDates
                ->unique()
                ->values();

            /*
        |--------------------------------------------------------------------------
        | BUILD PAID LEAVE RECORDS
        |--------------------------------------------------------------------------
        */

            $paidLeaveRecords = [];

            $totalPaidLeaveDays = 0;

            $totalPaidLeaveAmount = 0;

            foreach ($paidLeaves as $leave) {

                $leaveStart = Carbon::parse(
                    $leave->start_date
                )->startOfDay();

                $leaveEnd = Carbon::parse(
                    $leave->end_date
                )->startOfDay();

                /*
            |--------------------------------------------------------------------------
            | LIMIT LEAVE TO PAYROLL CUTOFF
            |--------------------------------------------------------------------------
            */

                if (
                    $leaveStart->lt(
                        $cutoffStart->copy()->startOfDay()
                    )
                ) {
                    $leaveStart = $cutoffStart
                        ->copy()
                        ->startOfDay();
                }

                if (
                    $leaveEnd->gt(
                        $cutoffEnd->copy()->startOfDay()
                    )
                ) {
                    $leaveEnd = $cutoffEnd
                        ->copy()
                        ->startOfDay();
                }

                if ($leaveStart->gt($leaveEnd)) {
                    continue;
                }

                /*
            |--------------------------------------------------------------------------
            | COUNT PAID LEAVE DAYS
            |--------------------------------------------------------------------------
            */

                $leaveDays = 0;

                $leavePeriod = CarbonPeriod::create(
                    $leaveStart,
                    $leaveEnd
                );

                foreach ($leavePeriod as $leaveDate) {

                    if ($leaveDate->isWeekend()) {
                        continue;
                    }

                    $leaveDays++;
                }

                if ($leaveDays <= 0) {
                    continue;
                }

                /*
            |--------------------------------------------------------------------------
            | LEAVE AMOUNT
            |--------------------------------------------------------------------------
            */

                $leaveAmount =
                    (float) $record->daily_rate
                    * $leaveDays;

                $totalPaidLeaveDays += $leaveDays;

                $totalPaidLeaveAmount += $leaveAmount;

                /*
            |--------------------------------------------------------------------------
            | ADD LEAVE TO PAYSLIP
            |--------------------------------------------------------------------------
            */

                $paidLeaveRecords[] = [

                    'leave_id' =>
                    $leave->id,

                    'leave_type_id' =>
                    $leave->leave_type_id,

                    'leave_type' =>
                    $leave->leave_name
                        ?? 'Paid Leave',

                    'start_date' =>
                    $leaveStart->toDateString(),

                    'end_date' =>
                    $leaveEnd->toDateString(),

                    'days' =>
                    $leaveDays,

                    'amount' =>
                    number_format(
                        $leaveAmount,
                        2
                    ),

                    'reason' =>
                    $leave->reason,

                    'is_paid' =>
                    (bool) $leave->is_paid,

                    'status' =>
                    $leave->status,
                ];
            }

            /*
        |--------------------------------------------------------------------------
        | ALLOWANCES
        |--------------------------------------------------------------------------
        */

            $allowances = $record->allowances
                ->map(function ($allowance) {

                    return [
                        'allowance_type' =>
                        $allowance->allowanceType->type_name
                            ?? 'Other Allowance',

                        'allowance_amount' =>
                        number_format(
                            $allowance->allowance_amount ?? 0,
                            2
                        ),
                    ];
                })
                ->values();

            /*
        |--------------------------------------------------------------------------
        | DEDUCTIONS
        |--------------------------------------------------------------------------
        */

            $deductions = $record->deductions
                ->map(function ($deduction) {

                    /*
                |--------------------------------------------------------------------------
                | LOAN
                |--------------------------------------------------------------------------
                */

                    if ($deduction->loan_id) {

                        return [
                            'deduction_type' =>
                            'Loan Payment',

                            'loan_name' =>
                            $deduction->loan->loanType->type_name
                                ?? 'Loan',

                            'deduction_amount' =>
                            number_format(
                                $deduction->deduction_amount ?? 0,
                                2
                            ),
                        ];
                    }

                    /*
                |--------------------------------------------------------------------------
                | BENEFIT
                |--------------------------------------------------------------------------
                */

                    if ($deduction->benefit_type_id) {

                        return [
                            'deduction_type' =>
                            $deduction->benefitType->benefit_name
                                ?? 'Other Deduction',

                            'deduction_amount' =>
                            number_format(
                                $deduction->deduction_amount ?? 0,
                                2
                            ),
                        ];
                    }

                    /*
                |--------------------------------------------------------------------------
                | OTHER DEDUCTION
                |--------------------------------------------------------------------------
                */

                    return [
                        'deduction_type' =>
                        $deduction->deduction_name
                            ?? 'Other Deduction',

                        'deduction_amount' =>
                        number_format(
                            $deduction->deduction_amount ?? 0,
                            2
                        ),
                    ];
                })
                ->values();

            /*
        |--------------------------------------------------------------------------
        | EMPLOYEE
        |--------------------------------------------------------------------------
        */

            $employee = $record->employee;

            $employeeName = trim(
                ($employee->first_name ?? '') . ' ' .
                    ($employee->middle_name ?? '') . ' ' .
                    ($employee->last_name ?? '')
            );

            /*
        |--------------------------------------------------------------------------
        | PERIOD RANGE
        |--------------------------------------------------------------------------
        */

            $periodRange =
                Carbon::parse(
                    $payrollPeriod->cutoff_start_date
                )->format('M d, Y')
                . ' - ' .
                Carbon::parse(
                    $payrollPeriod->cutoff_end_date
                )->format('M d, Y');

            /*
        |--------------------------------------------------------------------------
        | BASE PAY
        |--------------------------------------------------------------------------
        */

            $dailyRate =
                (float) ($record->daily_rate ?? 0);

            $basePay =
                $dailyRate
                * (float) ($record->days_worked ?? 0);

            /*
        |--------------------------------------------------------------------------
        | OVERTIME
        |--------------------------------------------------------------------------
        |
        | IMPORTANT:
        | Do NOT rely only on payroll_records.overtime_hours here.
        |
        | Get the actual Approved overtime requests for this employee
        | within this payroll cutoff.
        |
        |--------------------------------------------------------------------------
        */

            $approvedOvertimeRequests = OvertimeRequest::where(
                'employee_id',
                $record->employee_id
            )
                ->where('is_archived', 0)
                ->where('status', 'Approved')
                ->whereBetween('overtime_date', [
                    $cutoffStart->toDateString(),
                    $cutoffEnd->toDateString(),
                ])
                ->orderBy('overtime_date', 'asc')
                ->orderBy('start_time', 'asc')
                ->get();

            /*
        |--------------------------------------------------------------------------
        | TOTAL APPROVED OVERTIME HOURS
        |--------------------------------------------------------------------------
        */

            $overtimeHours = (float) $approvedOvertimeRequests
                ->sum(function ($overtime) {
                    return (float) $overtime->total_hours;
                });

            /*
        |--------------------------------------------------------------------------
        | HOURLY RATE
        |--------------------------------------------------------------------------
        */

            $hourlyRate = $dailyRate / 8;

            /*
        |--------------------------------------------------------------------------
        | OVERTIME RATE
        |--------------------------------------------------------------------------
        |
        | Regular overtime = 125% of hourly rate.
        |
        */

            $overtimeMultiplier = 1.25;

            $overtimeHourlyRate =
                $hourlyRate * $overtimeMultiplier;

            $overtimePay =
                $overtimeHours * $overtimeHourlyRate;

            /*
        |--------------------------------------------------------------------------
        | OVERTIME REQUEST DETAILS
        |--------------------------------------------------------------------------
        */

            $overtimeRecords = $approvedOvertimeRequests
                ->map(function ($overtime) {

                    return [
                        'id' =>
                        $overtime->id,

                        'overtime_date' =>
                        Carbon::parse(
                            $overtime->overtime_date
                        )->format('Y-m-d'),

                        'start_time' =>
                        Carbon::parse(
                            $overtime->start_time
                        )->format('H:i'),

                        'end_time' =>
                        Carbon::parse(
                            $overtime->end_time
                        )->format('H:i'),

                        'hours' =>
                        number_format(
                            (float) $overtime->total_hours,
                            2
                        ),

                        'reason' =>
                        $overtime->reason,

                        'status' =>
                        $overtime->status,
                    ];
                })
                ->values();

            /*
        |--------------------------------------------------------------------------
        | RESPONSE
        |--------------------------------------------------------------------------
        */

            return response()->json([

                'isSuccess' => true,

                'message' =>
                'Payslip retrieved successfully.',

                'data' => [

                    /*
                |--------------------------------------------------------------------------
                | EMPLOYEE
                |--------------------------------------------------------------------------
                */

                    'employee' => [

                        'id' =>
                        $employee->id,

                        'employee_id' =>
                        $employee->employee_id,

                        'name' =>
                        $employeeName,
                    ],

                    /*
                |--------------------------------------------------------------------------
                | PAYROLL PERIOD
                |--------------------------------------------------------------------------
                */

                    'payroll_period' => [

                        'id' =>
                        $payrollPeriod->id,

                        'period_name' =>
                        $payrollPeriod->period_name,

                        'pay_date' =>
                        $payrollPeriod->pay_date,

                        'cutoff_start_date' =>
                        $payrollPeriod->cutoff_start_date,

                        'cutoff_end_date' =>
                        $payrollPeriod->cutoff_end_date,

                        'period_range' =>
                        $periodRange,

                        'status' =>
                        $payrollPeriod->status,
                    ],

                    /*
                |--------------------------------------------------------------------------
                | PAY
                |--------------------------------------------------------------------------
                */

                    'pay' => [

                        'daily_rate' =>
                        number_format(
                            $dailyRate,
                            2
                        ),

                        'hourly_rate' =>
                        number_format(
                            $hourlyRate,
                            2
                        ),

                        'days_worked' =>
                        $record->days_worked,

                        'base_pay' =>
                        number_format(
                            $basePay,
                            2
                        ),

                        /*
                    |--------------------------------------------------------------------------
                    | OVERTIME
                    |--------------------------------------------------------------------------
                    */

                        'overtime' => [

                            'hours' =>
                            number_format(
                                $overtimeHours,
                                2
                            ),

                            'rate' => ($overtimeMultiplier * 100) . '%',

                            'hourly_rate' =>
                            number_format(
                                $overtimeHourlyRate,
                                2
                            ),

                            'pay' =>
                            number_format(
                                $overtimePay,
                                2
                            ),

                            'requests' =>
                            $overtimeRecords,
                        ],

                        'holiday_pay' =>
                        number_format(
                            $record->holiday_pay ?? 0,
                            2
                        ),

                        'night_diff_pay' =>
                        number_format(
                            $record->night_diff_pay ?? 0,
                            2
                        ),
                    ],

                    /*
                |--------------------------------------------------------------------------
                | PAID LEAVES
                |--------------------------------------------------------------------------
                */

                    'paid_leaves' =>
                    $paidLeaveRecords,

                    /*
                |--------------------------------------------------------------------------
                | HOLIDAYS
                |--------------------------------------------------------------------------
                */

                    'holidays' =>
                    $holidayRecords,

                    /*
                |--------------------------------------------------------------------------
                | ALLOWANCES
                |--------------------------------------------------------------------------
                */

                    'allowances' =>
                    $allowances,

                    /*
                |--------------------------------------------------------------------------
                | DEDUCTIONS
                |--------------------------------------------------------------------------
                */

                    'deductions' =>
                    $deductions,

                    /*
                |--------------------------------------------------------------------------
                | SUMMARY
                |--------------------------------------------------------------------------
                */

                    'summary' => [

                        'gross_base' =>
                        number_format(
                            $record->gross_base ?? 0,
                            2
                        ),

                        'paid_leave_days' =>
                        $totalPaidLeaveDays,

                        'paid_leave_amount' =>
                        number_format(
                            $totalPaidLeaveAmount,
                            2
                        ),

                        'total_allowances' =>
                        number_format(
                            $record->total_allowances ?? 0,
                            2
                        ),

                        'gross_pay' =>
                        number_format(
                            $record->gross_pay ?? 0,
                            2
                        ),

                        'total_loan_deductions' =>
                        number_format(
                            $record->total_loan_deductions ?? 0,
                            2
                        ),

                        'total_late_deductions' =>
                        number_format(
                            $record->total_late_deductions ?? 0,
                            2
                        ),

                        'total_deductions' =>
                        number_format(
                            $record->total_deductions ?? 0,
                            2
                        ),

                        'net_pay' =>
                        number_format(
                            $record->net_pay ?? 0,
                            2
                        ),
                    ],

                    /*
                |--------------------------------------------------------------------------
                | REMARKS
                |--------------------------------------------------------------------------
                */

                    'remarks' =>
                    $record->remarks,
                ],

            ], 200);
        } catch (\Exception $e) {

            Log::error(
                'Get Payslip Error: ' . $e->getMessage(),
                [
                    'record_id' =>
                    $recordId,

                    'trace' =>
                    $e->getTraceAsString(),
                ]
            );

            return response()->json([

                'isSuccess' => false,

                'message' =>
                'Failed to retrieve payslip.',

                'error' =>
                $e->getMessage(),

            ], 500);
        }
    }




    public function getMyPayslips(Request $request, $recordId)
    {
        try {

            // =========================================================
            // GET AUTHENTICATED EMPLOYEE
            // =========================================================
            $employee = auth()->user();

            if (!$employee) {
                return response()->json([
                    'isSuccess' => false,
                    'message'   => 'Unauthorized.',
                ], 403);
            }

            // =========================================================
            // GET PAYROLL RECORD
            // =========================================================
            $record = PayrollRecord::with([
                'payrollPeriod',
                'employee:id,base_salary',
                'allowances.allowanceType',
                'deductions.benefitType',
                'deductions.loan.loanType',
            ])
                ->where('employee_id', $employee->id)
                ->where('id', $recordId)
                ->where('is_archived', false)
                ->first();

            if (!$record) {
                return response()->json([
                    'isSuccess' => false,
                    'message'   => 'Payslip not found.',
                ], 404);
            }

            // =========================================================
            // PAYROLL PERIOD
            // =========================================================
            $payrollPeriod = $record->payrollPeriod;

            // =========================================================
            // HOLIDAYS
            // =========================================================
            $holidays = collect();

            if ($payrollPeriod) {
                $holidays = Holiday::whereBetween('holiday_date', [
                    $payrollPeriod->cutoff_start_date,
                    $payrollPeriod->cutoff_end_date,
                ])
                    ->orderBy('holiday_date', 'asc')
                    ->get();
            }

            // =========================================================
            // OVERTIME REQUESTS
            // Get approved, non-archived overtime requests
            // within the payroll cutoff period.
            // =========================================================
            $overtimeRequests = collect();

            if ($payrollPeriod) {
                $overtimeRequests = OvertimeRequest::where(
                    'employee_id',
                    $employee->id
                )
                    ->where('is_archived', 0)
                    ->where('status', 'Approved')
                    ->whereBetween('overtime_date', [
                        $payrollPeriod->cutoff_start_date,
                        $payrollPeriod->cutoff_end_date,
                    ])
                    ->orderBy('overtime_date', 'asc')
                    ->get();
            }

            // =========================================================
            // FORMAT OVERTIME DATA
            // =========================================================
            $overtimeData = $overtimeRequests->map(function ($overtime) {
                return [
                    'overtime_date' => Carbon::parse(
                        $overtime->overtime_date
                    )->format('F d, Y'),

                    'start_time' => Carbon::parse(
                        $overtime->start_time
                    )->format('h:i A'),

                    'end_time' => Carbon::parse(
                        $overtime->end_time
                    )->format('h:i A'),

                    'total_hours' => number_format(
                        $overtime->total_hours ?? 0,
                        2
                    ),

                    'reason' => $overtime->reason,

                    'status' => $overtime->status,
                ];
            })->values();

            // =========================================================
            // ALLOWANCES
            // =========================================================
            $allowances = $record->allowances->map(function ($a) {
                return [
                    'allowance_type' => $a->allowanceType->type_name
                        ?? 'Other Allowance',

                    'allowance_amount' => number_format(
                        $a->allowance_amount ?? 0,
                        2
                    ),
                ];
            })->values();

            // =========================================================
            // DEDUCTIONS
            // =========================================================
            $deductions = $record->deductions->map(function ($ded) {

                if ($ded->loan_id) {
                    return [
                        'deduction_type' => 'Loan Payment',

                        'loan_name' => $ded->loan->loanType->type_name
                            ?? 'Loan',

                        'deduction_amount' => number_format(
                            $ded->deduction_amount ?? 0,
                            2
                        ),
                    ];
                }

                if ($ded->benefit_type_id) {
                    return [
                        'deduction_type' => $ded->benefitType->benefit_name
                            ?? 'Other Deduction',

                        'deduction_amount' => number_format(
                            $ded->deduction_amount ?? 0,
                            2
                        ),
                    ];
                }

                return [
                    'deduction_type' => $ded->deduction_name
                        ?? 'Other Deduction',

                    'deduction_amount' => number_format(
                        $ded->deduction_amount ?? 0,
                        2
                    ),
                ];
            })->values();

            // =========================================================
            // HOLIDAY DATA
            // =========================================================
            $holidayData = $holidays->map(function ($holiday) {
                return [
                    'holiday_date' => Carbon::parse(
                        $holiday->holiday_date
                    )->format('F d, Y'),

                    'holiday_name' => $holiday->holiday_name
                        ?? 'Holiday',

                    'holiday_type' => $holiday->holiday_type
                        ?? 'Holiday',
                ];
            })->values();

            // =========================================================
            // NIGHT DIFFERENTIAL
            // =========================================================
            $nightDiffPay = (float) (
                $record->night_diff_pay ?? 0
            );

            // =========================================================
            // OVERTIME PAY CALCULATION
            // =========================================================
            $dailyRate = (float) (
                $record->daily_rate ?? 0
            );

            $hourlyRate = $dailyRate / 8;

            $overtimeHours = (float) (
                $record->overtime_hours ?? 0
            );

            // 125% overtime rate
            $overtimeMultiplier = 1.25;

            $overtimeHourlyRate =
                $hourlyRate * $overtimeMultiplier;

            $overtimePay =
                $overtimeHours * $overtimeHourlyRate;

            // =========================================================
            // RESPONSE
            // =========================================================
            return response()->json([
                'isSuccess' => true,

                'payslip' => [

                    // =================================================
                    // EMPLOYEE
                    // =================================================
                    'employee_name' =>
                    "{$employee->first_name} {$employee->last_name}",

                    // =================================================
                    // PAYROLL PERIOD
                    // =================================================
                    'period' =>
                    $payrollPeriod->period_name ?? 'N/A',

                    'cutoff_start_date' =>
                    $payrollPeriod
                        ? Carbon::parse(
                            $payrollPeriod->cutoff_start_date
                        )->format('F d, Y')
                        : null,

                    'cutoff_end_date' =>
                    $payrollPeriod
                        ? Carbon::parse(
                            $payrollPeriod->cutoff_end_date
                        )->format('F d, Y')
                        : null,

                    // =================================================
                    // SALARY
                    // =================================================
                    'base_salary' => number_format(
                        $employee->base_salary ?? 0,
                        2
                    ),

                    'daily_rate' => number_format(
                        $dailyRate,
                        2
                    ),

                    'hourly_rate' => number_format(
                        $hourlyRate,
                        2
                    ),

                    'days_worked' => number_format(
                        $record->days_worked ?? 0,
                        2
                    ),

                    'gross_base' => number_format(
                        $record->gross_base ?? 0,
                        2
                    ),

                    // =================================================
                    // OVERTIME
                    // =================================================
                    'overtime_hours' => number_format(
                        $overtimeHours,
                        2
                    ),

                    'overtime_rate' => ($overtimeMultiplier * 100) . '%',

                    'overtime_hourly_rate' => number_format(
                        $overtimeHourlyRate,
                        2
                    ),

                    'overtime_pay' => number_format(
                        $overtimePay,
                        2
                    ),

                    // =================================================
                    // OVERTIME REQUEST DETAILS
                    // =================================================
                    'overtime' => $overtimeData,

                    'total_overtime_requests' =>
                    $overtimeData->count(),

                    // =================================================
                    // NIGHT DIFFERENTIAL
                    // =================================================
                    'night_diff_pay' => number_format(
                        $nightDiffPay,
                        2
                    ),

                    // =================================================
                    // GROSS PAY
                    // =================================================
                    'gross_pay' => number_format(
                        $record->gross_pay ?? 0,
                        2
                    ),

                    // =================================================
                    // HOLIDAYS
                    // =================================================
                    'holidays' => $holidayData,

                    'total_holidays' =>
                    $holidayData->count(),

                    // =================================================
                    // ALLOWANCES
                    // =================================================
                    'allowances' => $allowances,

                    'total_allowances' => number_format(
                        $record->allowances->sum(
                            'allowance_amount'
                        ),
                        2
                    ),

                    // =================================================
                    // DEDUCTIONS
                    // =================================================
                    'deductions' => $deductions,

                    'total_late_deductions' => number_format(
                        $record->total_late_deductions ?? 0,
                        2
                    ),

                    'total_deductions' => number_format(
                        $record->total_deductions ?? 0,
                        2
                    ),

                    // =================================================
                    // NET PAY
                    // =================================================
                    'net_pay' => number_format(
                        $record->net_pay ?? 0,
                        2
                    ),

                    // =================================================
                    // REMARKS
                    // =================================================
                    'remarks' => $record->remarks,

                    // =================================================
                    // GENERATED DATE
                    // =================================================
                    'generated_at' =>
                    $record->created_at
                        ? $record->created_at->format(
                            'F d, Y h:i A'
                        )
                        : null,
                ],
            ]);
        } catch (\Exception $e) {

            Log::error(
                'Error fetching employee payslip: '
                    . $e->getMessage()
            );

            return response()->json([
                'isSuccess' => false,
                'message'   => 'Failed to fetch payslip.',
                'error'     => $e->getMessage(),
            ], 500);
        }
    }


    /**
     * Mark payroll period as processed
     */
    public function processPayroll($id)
    {
        try {
            $payroll = PayrollPeriod::findOrFail($id);
            $payroll->update(['status' => 'processed']);

            return response()->json([
                'isSuccess' => true,
                'message'   => 'Payroll period marked as processed successfully.',
                'data'      => $payroll,
            ]);
        } catch (\Exception $e) {
            Log::error('Error updating payroll status: ' . $e->getMessage());

            return response()->json([
                'isSuccess' => false,
                'message'   => 'Failed to update payroll status.',
                'error'     => $e->getMessage(),
            ], 500);
        }
    }

    /**
     *  Get payroll summary stats
     */
    public function getPayrollSummary()
    {
        try {
            $summary = [
                'total_periods'    => DB::table('payroll_periods')->where('is_archived', false)->count(),
                'processed'        => DB::table('payroll_periods')->where('status', 'processed')->where('is_archived', false)->count(),
                'drafts'           => DB::table('payroll_periods')->where('status', 'draft')->where('is_archived', false)->count(),
                'active_employees' => DB::table('employees')->where('is_active', 1)->count(),
            ];

            return response()->json([
                'isSuccess' => true,
                'data'      => $summary,
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'isSuccess' => false,
                'message'   => 'Failed to load payroll summary.',
                'error'     => $e->getMessage(),
            ], 500);
        }
    }


    // public function createThirteenthMonthPeriod(Request $request)
    // {
    //     $request->validate([
    //         'period_name' => 'required|string',
    //         'start_date'  => 'required|date',
    //         'end_date'    => 'required|date|after_or_equal:start_date',
    //         'employees'   => 'required|array|min:1',
    //         'employees.*.employee_id' => 'required|integer|exists:employees,id',
    //     ]);

    //     DB::beginTransaction();

    //     try {

    //         // ========================================
    //         // CREATE 13TH MONTH PERIOD
    //         // ========================================
    //         $period = ThirteenthMonthPeriod::create([
    //             'period_name' => $request->period_name,
    //             'start_date'  => $request->start_date,
    //             'end_date'    => $request->end_date,
    //             'is_locked'   => false,
    //             'is_draft'    => true,
    //             'is_archived' => false,
    //         ]);

    //         // ========================================
    //         // GET ONLY PROCESSED, NON-ARCHIVED PAYROLL PERIODS
    //         // ========================================
    //         $processedPeriodIds = PayrollPeriod::where('status', 'processed')
    //             ->where('is_archived', false)
    //             ->whereDate('cutoff_start_date', '<=', $period->end_date)
    //             ->whereDate('cutoff_end_date', '>=', $period->start_date)
    //             ->pluck('id');

    //         if ($processedPeriodIds->isEmpty()) {
    //             throw new \Exception(
    //                 'No processed payroll periods found within the selected 13th month period.'
    //             );
    //         }

    //         // ========================================
    //         // GENERATE 13TH MONTH PAY FOR EACH EMPLOYEE
    //         // ========================================
    //         foreach ($request->employees as $empData) {

    //             $employeeId = $empData['employee_id'];

    //             // ========================================
    //             // GET TOTAL BASIC SALARY + PAID LEAVE PAY
    //             // ========================================
    //             $totalBasicSalary = PayrollRecord::where('employee_id', $employeeId)
    //                 ->whereIn('payroll_period_id', $processedPeriodIds)
    //                 ->where('is_archived', false)
    //                 ->selectRaw('
    //                 SUM(
    //                     COALESCE(gross_base, 0) +
    //                     COALESCE(leave_pay, 0)
    //                 ) as total
    //             ')
    //                 ->value('total') ?? 0;

    //             // ========================================
    //             // CALCULATE 13TH MONTH PAY
    //             // ========================================
    //             $amount = round((float) $totalBasicSalary / 12, 2);

    //             // ========================================
    //             // INSERT OR UPDATE 13TH MONTH PAY
    //             // ========================================
    //             ThirteenthMonth::updateOrCreate(
    //                 [
    //                     'period_id'   => $period->id,
    //                     'employee_id' => $employeeId,
    //                 ],
    //                 [
    //                     'amount'      => $amount,
    //                     'remarks'     => null,
    //                     'is_archived' => false,
    //                 ]
    //             );
    //         }

    //         DB::commit();

    //         return response()->json([
    //             'isSuccess' => true,
    //             'message'   => '13th month period created successfully, including paid leave compensation.',

    //             'data' => [
    //                 'period' => $period,
    //                 'processed_payroll_periods' => $processedPeriodIds->count(),
    //             ],

    //         ], 201);
    //     } catch (\Exception $e) {

    //         DB::rollBack();

    //         Log::error('13th month generation failed: ' . $e->getMessage());

    //         return response()->json([
    //             'isSuccess' => false,
    //             'message'   => 'Failed to generate 13th month.',
    //             'error'     => $e->getMessage(),
    //         ], 500);
    //     }
    // }



    public function createThirteenthMonthPeriod(Request $request)
    {
        $request->validate([
            'period_name' => 'required|string',
            'start_date'  => 'required|date',
            'end_date'    => 'required|date|after_or_equal:start_date',
            'employees'   => 'required|array|min:1',
            'employees.*.employee_id' => 'required|integer|exists:employees,id',
        ]);

        DB::beginTransaction();

        try {

            // ========================================
            // CREATE OR REUSE EXISTING 13TH MONTH PERIOD
            // PREVENT DUPLICATE PERIODS
            // ========================================
            $period = ThirteenthMonthPeriod::whereDate(
                'start_date',
                $request->start_date
            )
                ->whereDate('end_date', $request->end_date)
                ->where('is_archived', false)
                ->orderByDesc('id')
                ->first();

            if ($period && $period->is_locked) {
                throw new \Exception(
                    'This 13th month period is locked and cannot be regenerated.'
                );
            }

            if (!$period) {
                $period = ThirteenthMonthPeriod::create([
                    'period_name' => $request->period_name,
                    'start_date'  => $request->start_date,
                    'end_date'    => $request->end_date,
                    'is_locked'   => false,
                    'is_draft'    => true,
                    'is_archived' => false,
                ]);
            } else {
                $period->update([
                    'period_name' => $request->period_name,
                ]);
            }

            // ========================================
            // GET PROCESSED, NON-ARCHIVED PAYROLL PERIODS
            // ========================================
            $processedPeriodIds = PayrollPeriod::where('status', 'processed')
                ->where('is_archived', false)
                ->whereDate('cutoff_start_date', '<=', $period->end_date)
                ->whereDate('cutoff_end_date', '>=', $period->start_date)
                ->pluck('id');

            if ($processedPeriodIds->isEmpty()) {
                throw new \Exception(
                    'No processed payroll periods found within the selected 13th month period.'
                );
            }

            // ========================================
            // GENERATE 13TH MONTH PAY FOR EACH EMPLOYEE
            // ========================================
            foreach ($request->employees as $empData) {

                $employeeId = $empData['employee_id'];

                // ========================================
                // BASIC SALARY + PAID LEAVE
                //
                // INCLUDED:
                // - Basic salary (gross_base)
                // - Paid leave (leave_pay)
                //
                // EXCLUDED:
                // - Holiday pay
                // - Overtime
                // - Night differential
                //
                // NOTE:
                // Night differential is a separate payroll
                // component. Do not deduct it again from
                // gross_base.
                // ========================================
                $totalBasicSalary = PayrollRecord::where(
                    'employee_id',
                    $employeeId
                )
                    ->whereIn('payroll_period_id', $processedPeriodIds)
                    ->where('is_archived', false)
                    ->selectRaw('
                    SUM(
                        COALESCE(gross_base, 0)
                        - COALESCE(holiday_pay, 0)
                        - (
                            (COALESCE(daily_rate, 0) / 8)
                            * 1.25
                            * COALESCE(overtime_hours, 0)
                        )
                        + COALESCE(leave_pay, 0)
                    ) AS total
                ')
                    ->value('total') ?? 0;

                // ========================================
                // CALCULATE 13TH MONTH PAY
                // ========================================
                $amount = round((float) $totalBasicSalary / 12, 2);

                // ========================================
                // INSERT OR UPDATE 13TH MONTH PAY
                // ========================================
                ThirteenthMonth::updateOrCreate(
                    [
                        'period_id'   => $period->id,
                        'employee_id' => $employeeId,
                    ],
                    [
                        'amount'      => $amount,
                        'remarks'     => null,
                        'is_archived' => false,
                    ]
                );
            }

            DB::commit();

            return response()->json([
                'isSuccess' => true,
                'message'   => '13th month period generated successfully. Basic salary and paid leave are included, while holiday pay, overtime, and night differential are excluded.',

                'data' => [
                    'period' => $period,
                    'processed_payroll_periods' => $processedPeriodIds->count(),
                    'employees_generated' => count($request->employees),
                ],

            ], 201);
        } catch (\Exception $e) {

            DB::rollBack();

            Log::error('13th month generation failed: ' . $e->getMessage());

            return response()->json([
                'isSuccess' => false,
                'message'   => 'Failed to generate 13th month.',
                'error'     => $e->getMessage(),
            ], 500);
        }
    }




    public function getThirteenthMonthPeriods()
    {
        $periods = ThirteenthMonthPeriod::where('is_archived', false)
            ->orderBy('created_at', 'desc')
            ->get();

        // ========================================
        // GET SUMMARY PER PERIOD
        // ========================================
        $periodSummaries = DB::table('thirteenth_month_pays')
            ->selectRaw('
            period_id,
            COUNT(*) AS total_employees,
            SUM(amount) AS total_amount
        ')
            ->where('thirteenth_month_pays.is_archived', false)
            ->groupBy('period_id')
            ->get()
            ->keyBy('period_id');

        // ========================================
        // ATTACH SUMMARY TO EACH PERIOD
        // ========================================
        $periods->transform(function ($period) use ($periodSummaries) {

            $summary = $periodSummaries->get($period->id);

            $period->summary = [
                'total_employees' => (int) ($summary->total_employees ?? 0),
                'total_amount' => round((float) ($summary->total_amount ?? 0), 2),
            ];

            return $period;
        });

        // ========================================
        // OVERALL SUMMARY
        // ========================================
        $overallSummary = DB::table('thirteenth_month_pays')
            ->where('thirteenth_month_pays.is_archived', false)
            ->join(
                'thirteenth_month_periods',
                'thirteenth_month_pays.period_id',
                '=',
                'thirteenth_month_periods.id'
            )
            ->where('thirteenth_month_periods.is_archived', false)
            ->selectRaw('
            COUNT(*) AS total_records,
            COUNT(DISTINCT thirteenth_month_pays.employee_id) AS total_employees,
            SUM(thirteenth_month_pays.amount) AS total_amount
        ')
            ->first();

        return response()->json([
            'isSuccess' => true,
            'message' => '13th month periods retrieved successfully.',

            'summary' => [
                'total_periods' => $periods->count(),
                'total_records' => (int) ($overallSummary->total_records ?? 0),
                'total_employees' => (int) ($overallSummary->total_employees ?? 0),
                'total_amount' => round((float) ($overallSummary->total_amount ?? 0), 2),
            ],

            'data' => $periods,
        ]);
    }




    public function getMyThirteenthMonthPayslip(Request $request)
    {
        try {

            // ========================================
            // GET AUTHENTICATED EMPLOYEE
            // ========================================
            $employee = auth()->user();

            if (!$employee) {
                return response()->json([
                    'isSuccess' => false,
                    'message'   => 'Unauthorized. Please log in.',
                ], 401);
            }

            // ========================================
            // GET EMPLOYEE'S 13TH MONTH PAY RECORDS
            // ========================================
            $pays = ThirteenthMonth::where('employee_id', $employee->id)
                ->where('is_archived', false)
                ->orderBy('created_at', 'desc')
                ->get();

            if ($pays->isEmpty()) {
                return response()->json([
                    'isSuccess' => true,
                    'message'   => 'No 13th month payslip records found.',
                    'data'      => [],
                    'summary'   => [
                        'total_records' => 0,
                        'total_amount'  => 0,
                    ],
                ]);
            }

            // ========================================
            // GET RELATED 13TH MONTH PERIODS
            // ========================================
            $periods = ThirteenthMonthPeriod::whereIn(
                'id',
                $pays->pluck('period_id')
            )
                ->where('is_archived', false)
                ->get()
                ->keyBy('id');

            // ========================================
            // FORMAT PAYSLIP DATA
            // ========================================
            $data = $pays->map(function ($pay) use ($periods) {

                $period = $periods->get($pay->period_id);

                // Determine payroll status
                if (!$period) {
                    $status = 'Unavailable';
                } elseif ($period->is_locked) {
                    $status = 'Locked';
                } elseif ($period->is_draft) {
                    $status = 'Draft';
                } else {
                    $status = 'Processed';
                }

                return [
                    'id'          => $pay->id,
                    'period_id'   => $pay->period_id,
                    'period_name' => $period?->period_name,
                    'start_date'  => $period?->start_date,
                    'end_date'    => $period?->end_date,
                    'amount'      => (float) $pay->amount,
                    'status'      => $status,
                    'remarks'     => $pay->remarks,
                    'created_at'  => $pay->created_at,
                ];
            });

            // ========================================
            // SUMMARY
            // ========================================
            $totalAmount = $pays->sum('amount');

            return response()->json([
                'isSuccess' => true,
                'message'   => '13th month payslips retrieved successfully.',
                'data'      => $data,
                'summary'   => [
                    'employee_id'   => $employee->employee_id,
                    'employee_name' => trim(
                        $employee->first_name . ' ' . $employee->last_name
                    ),
                    'total_records' => $pays->count(),
                    'total_amount'  => round($totalAmount, 2),
                ],
            ], 200);
        } catch (\Exception $e) {

            Log::error('Get employee 13th month payslip failed: ' . $e->getMessage());

            return response()->json([
                'isSuccess' => false,
                'message'   => 'Failed to retrieve 13th month payslips.',
                'error'     => $e->getMessage(),
            ], 500);
        }
    }



    public function getPaysByPeriod($periodId, Request $request)
    {
        $perPage = $request->input('per_page', 10);

        $pays = ThirteenthMonth::with([
            'employee:id,first_name,last_name,employee_id,department_id,position_id',
            'employee.department:id,department_name',
            'employee.position:id,position_name'
        ])
            ->where('period_id', $periodId)
            ->where('is_archived', false)
            ->orderBy('created_at', 'desc')
            ->paginate($perPage);

        // Format response to include department/position names directly
        $data = $pays->map(function ($pay) {
            return [
                'id' => $pay->id,
                'employee_id' => $pay->employee->employee_id,
                'employee_name' => $pay->employee->first_name . ' ' . $pay->employee->last_name,
                'department' => $pay->employee->department?->department_name,
                'position'   => $pay->employee->position?->position_name,
                'amount' => $pay->amount,
                'remarks' => $pay->remarks,
                'created_at' => $pay->created_at,
            ];
        });

        return response()->json([
            'isSuccess' => true,
            'data' => $data,
            'pagination' => [
                'total' => $pays->total(),
                'per_page' => $pays->perPage(),
                'current_page' => $pays->currentPage(),
                'last_page' => $pays->lastPage(),
            ],
        ]);
    }

    public function archivePayrollPeriod($id)
    {
        $period = PayrollPeriod::find($id);

        if (!$period) {
            return response()->json([
                'isSuccess' => false,
                'message'   => 'Payroll period not found.',
            ], 404);
        }

        // Archive the payroll period
        $period->update(['is_archived' => true]);

        // Archive all payroll records under this period
        PayrollRecord::where('payroll_period_id', $id)
            ->update(['is_archived' => true]);

        return response()->json([
            'isSuccess' => true,
            'message'   => 'Payroll period and related records archived successfully.',
            'data'      => $period->load('payrollRecords:id,payroll_period_id,is_archived'),
        ]);
    }


    public function archiveThirteenthMonthPeriod($id)
    {
        $period = ThirteenthMonthPeriod::find($id);

        if (!$period) {
            return response()->json([
                'isSuccess' => false,
                'message'   => '13th month payroll period not found.',
            ], 404);
        }

        if ($period->is_archived) {
            return response()->json([
                'isSuccess' => false,
                'message'   => '13th month payroll period is already archived.',
            ], 400);
        }

        $period->update([
            'is_archived' => true,
        ]);

        return response()->json([
            'isSuccess' => true,
            'message'   => '13th month payroll period archived successfully.',
            'data'      => $period->fresh(),
        ]);
    }


    public function processThirteenthMonthDraft($periodId)
    {
        try {
            DB::beginTransaction();

            $period = ThirteenthMonthPeriod::where('id', $periodId)
                ->where('is_archived', false)
                ->lockForUpdate()
                ->first();

            if (!$period) {
                DB::rollBack();

                return response()->json([
                    'isSuccess' => false,
                    'message' => 'Thirteenth month period not found.',
                ], 404);
            }

            if (!$period->is_draft) {
                DB::rollBack();

                return response()->json([
                    'isSuccess' => false,
                    'message' => 'This period has already been processed.',
                ], 422);
            }

            if ($period->is_locked) {
                DB::rollBack();

                return response()->json([
                    'isSuccess' => false,
                    'message' => 'This period is already locked.',
                ], 422);
            }

            // Finalize the draft period.
            $period->update([
                'is_draft' => false,
                'is_locked' => true,
            ]);

            DB::commit();

            return response()->json([
                'isSuccess' => true,
                'message' => 'Thirteenth month period successfully processed.',
                'data' => [
                    'id' => $period->id,
                    'period_name' => $period->period_name,
                    'start_date' => $period->start_date,
                    'end_date' => $period->end_date,
                    'is_draft' => $period->is_draft,
                    'is_locked' => $period->is_locked,
                ],
            ], 200);
        } catch (\Exception $e) {
            DB::rollBack();

            return response()->json([
                'isSuccess' => false,
                'message' => 'Failed to process thirteenth month period.',
                'error' => $e->getMessage(),
            ], 500);
        }
    }



    public function viewThirteenthMonthCalculation($periodId, $employeeId)
    {
        try {

            // ========================================
            // GET 13TH MONTH PERIOD
            // ========================================
            $period = ThirteenthMonthPeriod::where('id', $periodId)
                ->where('is_archived', false)
                ->first();

            if (!$period) {
                return response()->json([
                    'isSuccess' => false,
                    'message' => '13th month period not found.',
                ], 404);
            }

            // ========================================
            // GET EMPLOYEE
            // ========================================
            $employee = Employee::with([
                'department:id,department_name',
                'position:id,position_name'
            ])->find($employeeId);

            if (!$employee) {
                return response()->json([
                    'isSuccess' => false,
                    'message' => 'Employee not found.',
                ], 404);
            }

            // ========================================
            // GET GENERATED 13TH MONTH PAY RECORD
            // ========================================
            $thirteenthMonth = ThirteenthMonth::where('period_id', $periodId)
                ->where('employee_id', $employeeId)
                ->where('is_archived', false)
                ->first();

            if (!$thirteenthMonth) {
                return response()->json([
                    'isSuccess' => false,
                    'message' => '13th month pay record not found for this employee.',
                ], 404);
            }

            // ========================================
            // GET ONLY PROCESSED PAYROLL PERIODS
            // ========================================
            $payrollPeriods = PayrollPeriod::where('status', 'processed')
                ->where('is_archived', false)
                ->whereDate('cutoff_start_date', '<=', $period->end_date)
                ->whereDate('cutoff_end_date', '>=', $period->start_date)
                ->orderBy('cutoff_start_date', 'asc')
                ->get();

            $payrollPeriodIds = $payrollPeriods->pluck('id');

            // ========================================
            // GET EMPLOYEE PAYROLL RECORDS
            // ========================================
            $payrollRecords = PayrollRecord::where('employee_id', $employeeId)
                ->whereIn('payroll_period_id', $payrollPeriodIds)
                ->where('is_archived', false)
                ->orderBy('created_at', 'asc')
                ->get();

            // ========================================
            // MAP PAYROLL PERIOD INFORMATION
            // ========================================
            $periodLookup = $payrollPeriods->keyBy('id');

            $breakdown = $payrollRecords->map(function ($record) use ($periodLookup, $employee) {

                $payrollPeriod = $periodLookup->get($record->payroll_period_id);

                // ========================================
                // PAYROLL VALUES
                // ========================================
                $grossBase = (float) $record->gross_base;
                $leavePay = (float) $record->leave_pay;

                $holidayPay = (float) $record->holiday_pay;
                $nightDiffPay = (float) $record->night_diff_pay;

                $overtimeHours = (float) $record->overtime_hours;

                // ========================================
                // CALCULATE OVERTIME PAY
                // ========================================
                $overtimePay = (
                    ((float) $record->daily_rate / 8)
                    * 1.25
                    * $overtimeHours
                );

                // ========================================
                // EXCLUDE HOLIDAY AND OVERTIME PAY
                // NIGHT DIFFERENTIAL IS ALREADY SEPARATE
                // FROM GROSS_BASE, SO DO NOT SUBTRACT IT.
                // ========================================
                $totalExcluded = $holidayPay + $overtimePay;

                // ========================================
                // CALCULATE ELIGIBLE BASIC SALARY
                // ========================================
                $eligibleBasicSalary = $grossBase - $totalExcluded;

                // Add paid leave
                $totalBasicSalary = $eligibleBasicSalary + $leavePay;

                return [
                    'payroll_record_id' => $record->id,
                    'payroll_period_id' => $record->payroll_period_id,

                    'period_name' => $payrollPeriod?->period_name,
                    'cutoff_start_date' => $payrollPeriod?->cutoff_start_date,
                    'cutoff_end_date' => $payrollPeriod?->cutoff_end_date,
                    'pay_date' => $payrollPeriod?->pay_date,

                    'base_salary' => round((float) $employee->base_salary, 2),

                    // Original gross base
                    'gross_base' => round($grossBase, 2),

                    // Excluded compensation
                    'excluded_compensation' => [
                        'holiday_pay' => round($holidayPay, 2),
                        'overtime_hours' => round($overtimeHours, 2),
                        'overtime_pay' => round($overtimePay, 2),
                        'total_excluded' => round($totalExcluded, 2),
                    ],

                    // Informational only
                    'night_diff_pay' => round($nightDiffPay, 2),

                    // Eligible compensation
                    'eligible_basic_salary' => round($eligibleBasicSalary, 2),
                    'leave_pay' => round($leavePay, 2),

                    'total_basic_salary' => round($totalBasicSalary, 2),
                ];
            });

            // ========================================
            // CALCULATE TOTALS
            // ========================================
            $totalGrossBase = (float) $payrollRecords->sum('gross_base');

            $totalHolidayPay = (float) $payrollRecords->sum('holiday_pay');

            $totalNightDiffPay = (float) $payrollRecords->sum('night_diff_pay');

            // Calculate total overtime compensation
            $totalOvertimePay = $payrollRecords->sum(function ($record) {

                return (
                    ((float) $record->daily_rate / 8)
                    * 1.25
                    * (float) $record->overtime_hours
                );
            });

            // ========================================
            // TOTAL EXCLUDED COMPENSATION
            // NIGHT DIFFERENTIAL IS NOT SUBTRACTED
            // ========================================
            $totalExcludedCompensation = $totalHolidayPay
                + $totalOvertimePay;

            // ========================================
            // TOTAL ELIGIBLE BASIC SALARY
            // ========================================
            $totalEligibleBasicSalary = $totalGrossBase
                - $totalExcludedCompensation;

            // ========================================
            // TOTAL PAID LEAVE
            // ========================================
            $totalLeavePay = (float) $payrollRecords->sum('leave_pay');

            // ========================================
            // TOTAL BASIC SALARY
            // ========================================
            $totalBasicSalary = $totalEligibleBasicSalary
                + $totalLeavePay;

            // ========================================
            // CALCULATE 13TH MONTH PAY
            // ========================================
            $calculatedAmount = round($totalBasicSalary / 12, 2);

            $savedAmount = round((float) $thirteenthMonth->amount, 2);

            // ========================================
            // RESPONSE
            // ========================================
            return response()->json([

                'isSuccess' => true,
                'message' => '13th month calculation retrieved successfully.',

                'employee' => [
                    'id' => $employee->id,
                    'employee_id' => $employee->employee_id,

                    'employee_name' => trim(
                        $employee->first_name . ' ' . $employee->last_name
                    ),

                    'department' => $employee->department?->department_name,
                    'position' => $employee->position?->position_name,
                ],

                'thirteenth_month_period' => [
                    'id' => $period->id,
                    'period_name' => $period->period_name,
                    'start_date' => $period->start_date,
                    'end_date' => $period->end_date,
                ],

                'calculation' => [

                    'formula' => '(Eligible Basic Salary + Eligible Paid Leave Pay) / 12',

                    'total_payroll_periods' => $payrollRecords->count(),

                    'total_gross_base' => round($totalGrossBase, 2),

                    // Excluded compensation
                    'excluded_compensation' => [
                        'total_holiday_pay' => round($totalHolidayPay, 2),
                        'total_overtime_pay' => round($totalOvertimePay, 2),
                        'total_excluded' => round($totalExcludedCompensation, 2),
                    ],

                    // Informational only
                    'total_night_diff_pay' => round($totalNightDiffPay, 2),

                    // Eligible salary
                    'total_eligible_basic_salary' => round(
                        $totalEligibleBasicSalary,
                        2
                    ),

                    'total_leave_pay' => round($totalLeavePay, 2),

                    'total_basic_salary' => round($totalBasicSalary, 2),

                    'divisor' => 12,

                    'calculated_amount' => $calculatedAmount,

                    'saved_amount' => $savedAmount,
                ],

                'payroll_breakdown' => $breakdown,

                'payslip' => [
                    'id' => $thirteenthMonth->id,
                    'amount' => $savedAmount,
                    'remarks' => $thirteenthMonth->remarks,
                    'created_at' => $thirteenthMonth->created_at,
                ],

            ], 200);
        } catch (\Exception $e) {

            Log::error('View 13th month calculation failed: ' . $e->getMessage());

            return response()->json([
                'isSuccess' => false,
                'message' => 'Failed to retrieve 13th month calculation.',
                'error' => $e->getMessage(),
            ], 500);
        }
    }
}
