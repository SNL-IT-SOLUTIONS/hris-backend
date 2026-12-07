<?php

namespace App\Http\Controllers;

use App\Models\Attendance;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use App\Models\Leave;
use Illuminate\Support\Facades\Log;
use App\Models\LeaveType;
use App\Models\Employee;
use App\Models\EmployeeFace;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Validator;
use App\Models\EmployeeLeaveBalance;
use Exception;
use Illuminate\Support\Facades\Mail;
use App\Mail\ClockInNotification;
use App\Mail\EndOfDayReportMail;
use App\Mail\AdjustmentRequestMail;
use App\Models\AttendanceAdjustment;
use App\Models\EndOfDayReport;
use App\Models\EmployeeLeaveType;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

class AttendanceController extends Controller
{

    public function requestClockDateAdjustment(Request $request)
    {
        $request->validate([
            'adjusted_clock_date' => 'required|date',
            'adjusted_clock_in'   => 'nullable|date',
            'adjusted_clock_out'  => 'nullable|date',
            'reason'              => 'required|string|max:255',
        ]);

        $employee = auth()->user();

        $adjustedClockIn = $request->adjusted_clock_in
            ? Carbon::parse($request->adjusted_clock_in)
            : null;

        $adjustedClockOut = $request->adjusted_clock_out
            ? Carbon::parse($request->adjusted_clock_out)
            : null;

        // Find attendance (SAFE)
        $attendance = Attendance::where('employee_id', $employee->id)
            ->whereDate('clock_in', $request->adjusted_clock_date)
            ->first();

        // Create adjustment request
        $adjustment = AttendanceAdjustment::create([
            'attendance_id'        => optional($attendance)->id,
            'employee_id'          => $employee->id,
            'requested_clock_date' => $request->adjusted_clock_date,
            'requested_clock_in'   => $adjustedClockIn,
            'requested_clock_out'  => $adjustedClockOut,
            'reason'               => $request->reason,
            'status'               => 'pending',
        ]);

        // Mail HR (SAFE EVEN IF attendance is NULL)
        Mail::to('normanparaiso.abm12@gmail.com')
            ->send(new AdjustmentRequestMail($adjustment, $employee));

        return response()->json([
            'isSuccess' => true,
            'message'   => 'Adjustment request submitted successfully. HR has been notified.',
            'data'      => $adjustment,
        ]);
    }

    public function registerFace(Request $request)
    {
        try {
            $user = auth()->user();

            $request->validate([
                'face_image' => 'required|file|image|mimes:jpeg,jpg,png|max:5120',
            ]);

            // Save the uploaded file
            $file = $request->file('face_image');
            $path = $this->saveFileToPublic($file, 'face_' . $user->id . '_' . time());

            // Check if the employee already has a face record
            $faceRecord = EmployeeFace::where('employee_id', $user->id)->first();

            if ($faceRecord) {
                // Update existing face record
                $faceRecord->update(['face_image_path' => $path]);
            } else {
                // Create new face record
                $faceRecord = EmployeeFace::create([
                    'employee_id' => $user->id,
                    'face_image_path' => $path,
                ]);
            }

            // Update the employees table with the face_id
            $user->update(['face_id' => $faceRecord->id]);

            return response()->json([
                'message' => 'Face successfully registered!',
                'employee' => [
                    'id' => $user->id,
                    'name' => "{$user->first_name} {$user->last_name}",
                    'face_image_url' => asset($faceRecord->face_image_path),
                    'face_id' => $faceRecord->id,
                ],
            ], 200);
        } catch (\Exception $e) {
            return response()->json([
                'message' => 'Failed to register face.',
                'error' => $e->getMessage(),
            ], 500);
        }
    }


    /**
     * Display a listing of all attendance records.
     */
    public function getAllAttendances()
    {
        $user = auth()->user();

        if (!$user) {
            return response()->json([
                'isSuccess' => false,
                'message' => 'Unauthorized.',
            ], 401);
        }

        $attendances = Attendance::with([
            'employee:id,profile_picture,first_name,last_name,email,department_id,position_id',
            'approvedAdjustment'
        ])
            ->orderBy('created_at', 'desc')
            ->get();

        $attendances->transform(function ($attendance) {

            // If approved adjustment exists, override times
            if ($attendance->approvedAdjustment) {
                $attendance->clock_in  = $attendance->approvedAdjustment->requested_clock_in;
                $attendance->clock_out = $attendance->approvedAdjustment->requested_clock_out;
            }

            // Convert attendance images to full URL
            $attendance->clock_in_image = $attendance->clock_in_image
                ? asset($attendance->clock_in_image)
                : null;

            $attendance->clock_out_image = $attendance->clock_out_image
                ? asset($attendance->clock_out_image)
                : null;

            // Convert employee profile picture to full URL
            if ($attendance->employee && $attendance->employee->profile_picture) {
                $attendance->employee->profile_picture = asset($attendance->employee->profile_picture);
            }

            return $attendance;
        });

        return response()->json([
            'isSuccess' => true,
            'data' => $attendances,
        ]);
    }


    public function getEmployeeAttendanceReport(Request $request)
    {
        $query = Attendance::with([
            'employee:id,profile_picture,first_name,last_name,email,department_id,position_id',
            'approvedAdjustment'
        ]);

        // Filter by employee
        if ($request->employee_id) {
            $query->where('employee_id', $request->employee_id);
        }

        // Filter by month
        if ($request->month) {
            $query->whereMonth('clock_in', $request->month);
        }

        // Filter by year
        if ($request->year) {
            $query->whereYear('clock_in', $request->year);
        }

        $attendances = $query->orderBy('clock_in', 'desc')->get();

        $attendances->transform(function ($attendance) {

            // Override times if approved adjustment exists
            $clockIn = $attendance->clock_in;
            $clockOut = $attendance->clock_out;

            if ($attendance->approvedAdjustment) {
                $clockIn  = $attendance->approvedAdjustment->requested_clock_in;
                $clockOut = $attendance->approvedAdjustment->requested_clock_out;
            }

            // Convert to Philippine Time and format with AM/PM
            $attendance->clock_in  = $clockIn ? Carbon::parse($clockIn)->timezone('Asia/Manila')->format('h:i A') : null;
            $attendance->clock_out = $clockOut ? Carbon::parse($clockOut)->timezone('Asia/Manila')->format('h:i A') : null;

            // Convert attendance images
            $attendance->clock_in_image = $attendance->clock_in_image
                ? asset($attendance->clock_in_image)
                : null;

            $attendance->clock_out_image = $attendance->clock_out_image
                ? asset($attendance->clock_out_image)
                : null;

            // Convert profile picture
            if ($attendance->employee && $attendance->employee->profile_picture) {
                $attendance->employee->profile_picture = asset($attendance->employee->profile_picture);
            }

            return $attendance;
        });

        return response()->json([
            'isSuccess' => true,
            'data' => $attendances
        ]);
    }



    public function getMyLeaveBalances()
    {
        try {

            // ========================================
            // GET AUTHENTICATED EMPLOYEE
            // ========================================

            $user = auth()->user();

            if (!$user) {
                return response()->json([
                    'isSuccess' => false,
                    'message'   => 'Unauthenticated.',
                ], 401);
            }

            $employeeId = $user->id;

            // ========================================
            // GET ASSIGNED LEAVE BALANCES
            // ========================================

            $assignments = EmployeeLeaveType::with('leaveType')
                ->where('employee_id', $employeeId)
                ->where('is_archived', 0)
                ->whereHas('leaveType', function ($query) {
                    $query->where('is_archived', 0);
                })
                ->get();

            // ========================================
            // GET SHARED LEAVE BALANCES
            // ========================================

            $sharedBalances = DB::table('employee_leave_balances')
                ->where('employee_id', $employeeId)
                ->where('is_archived', 0)
                ->get()
                ->keyBy('balance_group');

            // ========================================
            // FORMAT LEAVE BALANCES
            // ========================================

            $balances = $assignments
                ->map(function ($assignment) use ($sharedBalances) {

                    $leaveType = $assignment->leaveType;

                    if (!$leaveType) {
                        return null;
                    }

                    $balanceGroup = $leaveType->balance_group ?? null;

                    // ========================================
                    // DETERMINE BALANCE SOURCE
                    // ========================================

                    if (!empty($balanceGroup)) {

                        // Shared leave balance
                        $sharedBalance = $sharedBalances->get($balanceGroup);

                        $allocatedDays = $sharedBalance
                            ? $sharedBalance->allocated_days
                            : 0;

                        $usedDays = $sharedBalance
                            ? $sharedBalance->used_days
                            : 0;

                        $remainingDays = $sharedBalance
                            ? $sharedBalance->remaining_days
                            : 0;
                    } else {

                        // Individual leave balance
                        $allocatedDays = $assignment->allocated_days;
                        $usedDays = $assignment->used_days;
                        $remainingDays = $assignment->remaining_days;
                    }

                    // ========================================
                    // RESPONSE DATA
                    // ========================================

                    return [
                        'leave_type_id' => $leaveType->id,
                        'leave_name' => $leaveType->leave_name,

                        // ========================================
                        // BALANCE GROUP
                        // ========================================

                        'balance_group' => $balanceGroup,

                        // ========================================
                        // ASSIGNMENT STATUS
                        // ========================================

                        'assignment_is_active' => (bool) $assignment->is_active,

                        // ========================================
                        // LEAVE TYPE STATUS
                        // ========================================

                        'leave_type_is_active' => (bool) $leaveType->is_active,

                        // ========================================
                        // OVERALL STATUS
                        // ========================================

                        'is_active' => (
                            $assignment->is_active == 1 &&
                            $leaveType->is_active == 1
                        ),

                        // ========================================
                        // LEAVE BALANCE
                        // ========================================

                        'allocated_days' => (float) $allocatedDays,

                        'used_days' => (float) $usedDays,

                        'remaining_days' => max(
                            (float) $remainingDays,
                            0
                        ),

                        // ========================================
                        // LEAVE TYPE INFORMATION
                        // ========================================

                        'max_days' => $leaveType->max_days,

                        'is_paid' => (bool) $leaveType->is_paid,
                    ];
                })
                ->filter()
                ->values();

            // ========================================
            // RESPONSE
            // ========================================

            return response()->json([
                'isSuccess' => true,
                'data' => $balances,
            ], 200);
        } catch (\Exception $e) {

            Log::error('Failed to retrieve employee leave balances.', [
                'employee_id' => auth()->id(),
                'error' => $e->getMessage(),
            ]);

            return response()->json([
                'isSuccess' => false,
                'message'   => 'Failed to retrieve leave balances.',
                'error'     => $e->getMessage(),
            ], 500);
        }
    }





    public function getAllLeaves()
    {
        try {

            // ========================================
            // GET ALL LEAVE REQUESTS
            // ========================================

            $leaves = Leave::with([
                'employee:id,first_name,last_name,email,profile_picture',
                'leaveType:id,leave_name,balance_group'
            ])
                ->where('is_archived', 0)

                ->whereHas('employee', function ($query) {
                    $query->where('is_archived', 0);
                })

                ->whereHas('leaveType', function ($query) {
                    $query->where('is_archived', 0);
                })

                ->orderBy('created_at', 'desc')
                ->get();

            // ========================================
            // FORMAT RESPONSE DATA
            // ========================================

            $leaves->transform(function ($leave) {

                // Convert profile picture to full URL
                if (
                    $leave->employee &&
                    $leave->employee->profile_picture
                ) {
                    $leave->employee->profile_picture = asset(
                        $leave->employee->profile_picture
                    );
                }

                return $leave;
            });

            // ========================================
            // SUCCESS RESPONSE
            // ========================================

            return response()->json([
                'isSuccess' => true,
                'data'      => $leaves,
                'summary'   => [
                    'total' => $leaves->count(),
                    'pending' => $leaves->where('status', 'Pending')->count(),
                    'approved' => $leaves->where('status', 'Approved')->count(),
                    'rejected' => $leaves->where('status', 'Rejected')->count(),
                ],
            ], 200);
        } catch (\Exception $e) {

            Log::error('Failed to retrieve all leave requests.', [
                'error' => $e->getMessage(),
            ]);

            return response()->json([
                'isSuccess' => false,
                'message'   => 'Failed to retrieve leave requests.',
                'error'     => $e->getMessage(),
            ], 500);
        }
    }



    public function confirmLeave(Request $request, $id)
    {
        try {

            // ========================================
            // VALIDATE STATUS
            // ========================================
            $validated = $request->validate([
                'status' => 'required|in:Approved,Rejected',
            ]);

            // ========================================
            // PROCESS LEAVE CONFIRMATION
            // ========================================
            $result = DB::transaction(function () use ($id, $validated) {

                // Lock leave request to prevent duplicate approval
                $leave = Leave::where('id', $id)
                    ->where('is_archived', 0)
                    ->lockForUpdate()
                    ->first();

                if (!$leave) {
                    return [
                        'error' => true,
                        'status' => 404,
                        'message' => 'Leave request not found.',
                    ];
                }

                // Only pending requests can be confirmed
                if ($leave->status !== 'Pending') {
                    return [
                        'error' => true,
                        'status' => 422,
                        'message' => "This leave request has already been {$leave->status}.",
                    ];
                }

                // ========================================
                // REJECT LEAVE
                // ========================================
                if ($validated['status'] === 'Rejected') {

                    $leave->update([
                        'status' => 'Rejected',
                        'is_paid' => 0,
                    ]);

                    return [
                        'error' => false,
                        'leave' => $leave->fresh(),
                        'balance' => null,
                        'rejected' => true,
                    ];
                }

                // ========================================
                // APPROVE LEAVE
                // ========================================

                // Fetch leave type
                $leaveType = LeaveType::where('id', $leave->leave_type_id)
                    ->first();

                if (!$leaveType) {
                    return [
                        'error' => true,
                        'status' => 422,
                        'message' => 'The leave type associated with this request could not be found.',
                    ];
                }

                // ========================================
                // VALIDATE EMPLOYEE LEAVE ASSIGNMENT
                // ========================================
                $employeeLeave = EmployeeLeaveType::where(
                    'employee_id',
                    $leave->employee_id
                )
                    ->where('leave_type_id', $leave->leave_type_id)
                    ->where('is_archived', 0)
                    ->where('is_active', 1)
                    ->lockForUpdate()
                    ->first();

                if (!$employeeLeave) {
                    return [
                        'error' => true,
                        'status' => 422,
                        'message' => 'This leave type has not been assigned or is inactive for the employee.',
                    ];
                }

                $requestedDays = (float) $leave->total_days;

                if ($requestedDays <= 0) {
                    return [
                        'error' => true,
                        'status' => 422,
                        'message' => 'This leave request has an invalid number of leave days.',
                    ];
                }

                // ========================================
                // CHECK WHETHER LEAVE USES SHARED BALANCE
                // ========================================
                $balanceGroup = $leaveType->balance_group;

                if (!empty($balanceGroup)) {

                    // ====================================
                    // SHARED BALANCE: SIL / SICK LEAVE
                    // ====================================

                    $sharedBalance = DB::table('employee_leave_balances')
                        ->where('employee_id', $leave->employee_id)
                        ->where('balance_group', $balanceGroup)
                        ->where('is_archived', 0)
                        ->lockForUpdate()
                        ->first();

                    if (!$sharedBalance) {
                        return [
                            'error' => true,
                            'status' => 422,
                            'message' => 'The employee shared leave balance has not been initialized.',
                        ];
                    }

                    $allocatedDays = (float) $sharedBalance->allocated_days;
                    $usedDays = (float) $sharedBalance->used_days;
                    $remainingDays = (float) $sharedBalance->remaining_days;

                    // Get all leave types under the same balance group
                    $sharedLeaveTypeIds = LeaveType::where(
                        'balance_group',
                        $balanceGroup
                    )
                        ->where('is_archived', 0)
                        ->pluck('id')
                        ->toArray();

                    // Count OTHER pending requests in the shared group
                    $otherPendingDays = Leave::where(
                        'employee_id',
                        $leave->employee_id
                    )
                        ->where('is_archived', 0)
                        ->where('status', 'Pending')
                        ->where('id', '!=', $leave->id)
                        ->whereIn('leave_type_id', $sharedLeaveTypeIds)
                        ->sum('total_days');

                    // Check that approving this request will not
                    // leave insufficient balance for other pending requests
                    $newRemainingDays = $remainingDays - $requestedDays;

                    if ($newRemainingDays < 0) {
                        return [
                            'error' => true,
                            'status' => 422,
                            'message' => 'The employee does not have enough remaining shared leave balance.',
                            'remaining_days' => $remainingDays,
                            'requested_days' => $requestedDays,
                        ];
                    }

                    if ($newRemainingDays < (float) $otherPendingDays) {
                        return [
                            'error' => true,
                            'status' => 422,
                            'message' => 'Approving this request would leave insufficient balance for other pending leave requests.',
                            'remaining_days' => $remainingDays,
                            'requested_days' => $requestedDays,
                            'other_pending_days' => (float) $otherPendingDays,
                        ];
                    }

                    // ====================================
                    // UPDATE SHARED BALANCE
                    // ====================================
                    $newUsedDays = $usedDays + $requestedDays;

                    DB::table('employee_leave_balances')
                        ->where('id', $sharedBalance->id)
                        ->update([
                            'used_days' => $newUsedDays,
                            'remaining_days' => max(0, $newRemainingDays),
                            'updated_at' => now(),
                        ]);

                    // ====================================
                    // SYNCHRONIZE ALL ASSIGNMENTS
                    // IN THE SAME BALANCE GROUP
                    // ====================================
                    EmployeeLeaveType::where(
                        'employee_id',
                        $leave->employee_id
                    )
                        ->where('is_archived', 0)
                        ->where('is_active', 1)
                        ->whereHas('leaveType', function ($query) use ($balanceGroup) {
                            $query->where('balance_group', $balanceGroup)
                                ->where('is_archived', 0);
                        })
                        ->update([
                            'allocated_days' => $allocatedDays,
                            'used_days' => $newUsedDays,
                            'remaining_days' => max(0, $newRemainingDays),
                            'updated_at' => now(),
                        ]);

                    $balanceResponse = [
                        'balance_group' => $balanceGroup,
                        'allocated_days' => $allocatedDays,
                        'used_days' => $newUsedDays,
                        'remaining_days' => max(0, $newRemainingDays),
                    ];
                } else {

                    // ====================================
                    // NORMAL INDIVIDUAL LEAVE BALANCE
                    // ====================================
                    $allocatedDays = (float) $employeeLeave->allocated_days;
                    $usedDays = (float) $employeeLeave->used_days;
                    $remainingDays = (float) $employeeLeave->remaining_days;

                    // Count other pending requests for this leave type
                    $otherPendingDays = Leave::where(
                        'employee_id',
                        $leave->employee_id
                    )
                        ->where('leave_type_id', $leave->leave_type_id)
                        ->where('is_archived', 0)
                        ->where('status', 'Pending')
                        ->where('id', '!=', $leave->id)
                        ->sum('total_days');

                    $newRemainingDays = $remainingDays - $requestedDays;

                    if ($newRemainingDays < 0) {
                        return [
                            'error' => true,
                            'status' => 422,
                            'message' => 'The employee does not have enough remaining leave balance.',
                            'remaining_days' => $remainingDays,
                            'requested_days' => $requestedDays,
                        ];
                    }

                    if ($newRemainingDays < (float) $otherPendingDays) {
                        return [
                            'error' => true,
                            'status' => 422,
                            'message' => 'Approving this request would leave insufficient balance for other pending leave requests.',
                            'remaining_days' => $remainingDays,
                            'requested_days' => $requestedDays,
                            'other_pending_days' => (float) $otherPendingDays,
                        ];
                    }

                    $newUsedDays = $usedDays + $requestedDays;

                    // Update individual assignment
                    $employeeLeave->update([
                        'used_days' => $newUsedDays,
                        'remaining_days' => max(0, $newRemainingDays),
                    ]);

                    $balanceResponse = [
                        'allocated_days' => $allocatedDays,
                        'used_days' => $newUsedDays,
                        'remaining_days' => max(0, $newRemainingDays),
                    ];
                }

                // ========================================
                // APPROVE LEAVE REQUEST
                // ========================================
                $leave->update([
                    'status' => 'Approved',
                    'is_paid' => 1,
                ]);

                return [
                    'error' => false,
                    'leave' => $leave->fresh(),
                    'balance' => $balanceResponse,
                    'rejected' => false,
                ];
            });

            // ========================================
            // HANDLE ERRORS
            // ========================================
            if ($result['error']) {
                return response()->json([
                    'isSuccess' => false,
                    'message' => $result['message'],
                    'data' => $result,
                ], $result['status']);
            }

            // ========================================
            // REJECTION RESPONSE
            // ========================================
            if ($result['rejected']) {

                Log::info(
                    "Leave request ID {$id} rejected for employee ID {$result['leave']->employee_id}."
                );

                return response()->json([
                    'isSuccess' => true,
                    'message' => 'Leave request rejected successfully.',
                    'leave' => $result['leave'],
                ], 200);
            }

            // ========================================
            // LOG APPROVAL
            // ========================================
            Log::info(
                "Leave request ID {$id} approved for employee ID " .
                    "{$result['leave']->employee_id}. " .
                    "{$result['leave']->total_days} working day(s) deducted."
            );

            // ========================================
            // SUCCESS RESPONSE
            // ========================================
            return response()->json([
                'isSuccess' => true,
                'message' => 'Leave request approved successfully.',
                'leave' => $result['leave'],
                'balance' => $result['balance'],
            ], 200);
        } catch (\Illuminate\Validation\ValidationException $e) {

            return response()->json([
                'isSuccess' => false,
                'message' => 'The given data was invalid.',
                'errors' => $e->errors(),
            ], 422);
        } catch (\Exception $e) {

            Log::error(
                'Error confirming leave request: ' . $e->getMessage(),
                [
                    'leave_id' => $id,
                ]
            );

            return response()->json([
                'isSuccess' => false,
                'message' => 'Failed to confirm leave request.',
                'error' => $e->getMessage(),
            ], 500);
        }
    }




    /**
     * Clock In
     */




    public function clockIn(Request $request)
    {
        try {
            $user = auth()->user();

            if (!$user) {
                return response()->json([
                    'message' => 'Unauthorized. Please log in.'
                ], 401);
            }

            $validator = Validator::make($request->all(), [
                'face_image' => 'nullable|file|image|mimes:jpeg,png,jpg|max:5120',
            ]);

            if ($validator->fails()) {
                return response()->json([
                    'message' => 'Invalid image.',
                    'errors' => $validator->errors()
                ], 422);
            }

            $employee = $user;

            $today = now()->toDateString();

            /*
        |--------------------------------------------------------------------------
        | GET EMPLOYEE SHIFT
        |--------------------------------------------------------------------------
        */

            $shiftStartTime = $employee->shift_start ?? '08:00:00';
            $shiftEndTime = $employee->shift_end ?? '17:00:00';

            $clockInTime = now();

            /*
        |--------------------------------------------------------------------------
        | AUTO-MARK PREVIOUS UNFINISHED ATTENDANCE AS ABSENT
        |--------------------------------------------------------------------------
        | If an employee forgot to clock out on a previous day,
        | automatically mark that attendance as Absent.
        |--------------------------------------------------------------------------
        */

            $unfinishedAttendance = Attendance::where('employee_id', $employee->id)
                ->whereNull('clock_out')
                ->whereDate('clock_in', '<', $today)
                ->get();

            foreach ($unfinishedAttendance as $record) {

                $record->update([
                    'status' => 'Absent',
                    'is_late' => 0,
                    'late_minutes' => 0,
                    'late_deduction' => 0,
                ]);
            }

            /*
        |--------------------------------------------------------------------------
        | BLOCK IF THERE IS STILL AN OPEN ATTENDANCE TODAY
        |--------------------------------------------------------------------------
        */

            $openAttendance = Attendance::where('employee_id', $employee->id)
                ->whereNull('clock_out')
                ->whereDate('clock_in', $today)
                ->latest('clock_in')
                ->first();

            if ($openAttendance) {
                return response()->json([
                    'message' => 'You must clock out before clocking in again.'
                ], 400);
            }

            /*
        |--------------------------------------------------------------------------
        | PREVENT ACCIDENTAL RE-CLOCK-IN
        |--------------------------------------------------------------------------
        */

            $lastAttendance = Attendance::where('employee_id', $employee->id)
                ->whereNotNull('clock_out')
                ->latest('clock_in')
                ->first();

            if ($lastAttendance) {

                $hoursSinceClockOut = Carbon::parse(
                    $lastAttendance->clock_out
                )->diffInHours(now());

                $cooldownHours = 1;

                if ($hoursSinceClockOut < $cooldownHours) {
                    return response()->json([
                        'message' => 'You recently clocked out. Please wait before clocking in again.'
                    ], 400);
                }
            }

            /*
        |--------------------------------------------------------------------------
        | SAVE CLOCK-IN IMAGE
        |--------------------------------------------------------------------------
        */

            $imagePath = null;

            if ($request->hasFile('face_image')) {

                $uploadedFile = $request->file('face_image');

                $imagePath = $this->saveFileToPublic(
                    $uploadedFile,
                    'attendance_in_' . $employee->id . '_' . time()
                );
            }

            /*
        |--------------------------------------------------------------------------
        | ATTENDANCE STATUS
        |--------------------------------------------------------------------------
        | Late computation temporarily disabled.
        |--------------------------------------------------------------------------
        */

            $status = 'Present';
            $isLate = 0;
            $lateMinutes = 0;
            $lateDeduction = 0;

            /*
        |--------------------------------------------------------------------------
        | CREATE ATTENDANCE RECORD
        |--------------------------------------------------------------------------
        */

            $attendance = Attendance::create([
                'employee_id' => $employee->id,
                'clock_in' => $clockInTime,
                'status' => $status,
                'is_late' => $isLate,
                'late_minutes' => $lateMinutes,
                'late_deduction' => $lateDeduction,
                'method' => $request->hasFile('face_image')
                    ? 'Facial Recognition'
                    : 'Manual',
                'clock_in_image' => $imagePath,
            ]);

            /*
        |--------------------------------------------------------------------------
        | SEND CLOCK-IN EMAIL
        |--------------------------------------------------------------------------
        */

            $dateNow = now()->format('Y-m-d H:i:s');

            Mail::to('hello@snlvirtualpartner.com')->send(
                new ClockInNotification($employee, $dateNow)
            );

            /*
        |--------------------------------------------------------------------------
        | RESPONSE
        |--------------------------------------------------------------------------
        */

            return response()->json([
                'message' => 'Clocked in successfully!',
                'employee' => $employee->first_name . ' ' . $employee->last_name,

                'attendance' => [
                    'id' => $attendance->id,
                    'clock_in' => $attendance->clock_in,
                    'status' => $attendance->status,

                    'shift_start' => $shiftStartTime,
                    'shift_end' => $shiftEndTime,

                    'late_minutes' => 0,
                    'late_deduction' => 0,

                    'method' => $attendance->method,
                    'clock_in_image' => $attendance->clock_in_image,
                ],

            ], 200);
        } catch (Exception $e) {

            return response()->json([
                'message' => 'Failed to clock in.',
                'error' => $e->getMessage()
            ], 500);
        }
    }



    public function clockOut(Request $request)
    {
        try {
            $user = auth()->user();

            if (!$user) {
                return response()->json([
                    'message' => 'Unauthorized. Please log in.'
                ], 401);
            }

            $validator = Validator::make($request->all(), [
                'report_today' => 'nullable|string',
                'face_image'   => 'nullable|file|image|mimes:jpeg,png,jpg|max:5120',
                'cc_emails'    => 'nullable|string',
                'subject'      => 'nullable|string|max:255',
            ]);

            if ($validator->fails()) {
                return response()->json([
                    'message' => 'Invalid input.',
                    'errors'  => $validator->errors()
                ], 422);
            }

            $employee = $user;

            // Find latest open attendance
            $attendance = Attendance::where('employee_id', $employee->id)
                ->whereNull('clock_out')
                ->orderBy('clock_in', 'desc')
                ->first();

            if (!$attendance) {
                return response()->json([
                    'message' => 'You have not clocked in yet.'
                ], 400);
            }

            if ($attendance->clock_out !== null) {
                return response()->json([
                    'message' => 'Already clocked out.'
                ], 400);
            }

            // Save clock-out image
            $imagePath = null;
            if ($request->hasFile('face_image')) {
                $uploadedFile = $request->file('face_image');
                $imagePath = $this->saveFileToPublic(
                    $uploadedFile,
                    'attendance_out_' . $employee->id . '_' . time()
                );
            }

            // Update attendance record
            $attendance->clock_out = Carbon::now();
            $attendance->clock_out_image = $imagePath;
            $attendance->report_today = $request->report_today;
            $attendance->method = $request->hasFile('face_image') ? 'Facial Recognition' : 'Manual';

            // Calculate hours worked
            if (method_exists($attendance, 'calculateHoursWorked')) {
                $attendance->calculateHoursWorked();
            } else {
                if ($attendance->clock_in && $attendance->clock_out) {
                    $attendance->hours_worked = Carbon::parse($attendance->clock_in)
                        ->diffInMinutes(Carbon::parse($attendance->clock_out)) / 60;
                }
            }

            $attendance->save();

            // Prepare email
            $employeeName = $employee->first_name . ' ' . $employee->last_name;
            $subject = $request->subject ?: "End of Day Report - {$employeeName} - " . now()->format('m/d/y');

            $reportBody = $attendance->report_today;

            // Process CC emails if provided
            $ccEmails = [];
            if ($request->cc_emails) {
                $ccEmails = array_map('trim', explode(',', $request->cc_emails));
            }

            // Send EOD email
            Mail::to('hello@snlvirtualpartner.com')
                ->cc($ccEmails)
                ->send(new EndOfDayReportMail($subject, $reportBody));

            return response()->json([
                'message'  => 'Clocked out successfully! Email sent.',
                'employee' => $employeeName,
                'attendance' => [
                    'id'             => $attendance->id,
                    'clock_in'       => $attendance->clock_in,
                    'clock_out'      => $attendance->clock_out,
                    'hours_worked'   => $attendance->hours_worked ?? null,
                    'method'         => $attendance->method,
                    'report_today'   => $attendance->report_today,
                    'clock_out_image' => $attendance->clock_out_image,
                ]
            ], 200);
        } catch (\Exception $e) {
            return response()->json([
                'message' => 'Failed to clock out.',
                'error'   => $e->getMessage()
            ], 500);
        }
    }


    public function markAbsent(Request $request)
    {
        try {

            $request->validate([
                'employee_ids'   => 'required|array|min:1',
                'employee_ids.*' => 'exists:employees,id',
            ]);

            $marked = [];
            $skipped = [];

            foreach ($request->employee_ids as $employeeId) {

                $existingAttendance = Attendance::where('employee_id', $employeeId)
                    ->whereDate('created_at', Carbon::today())
                    ->exists();

                if ($existingAttendance) {
                    $skipped[] = [
                        'employee_id' => $employeeId,
                        'reason' => 'Attendance already recorded today.'
                    ];
                    continue;
                }

                $attendance = Attendance::create([
                    'employee_id'    => $employeeId,
                    'status'         => 'Absent',
                    'hours_worked'   => 0,
                    'is_late'        => 0,
                    'late_minutes'   => 0,
                    'late_deduction' => 0,
                    'remarks'        => 'Marked absent by administrator',
                    'method'         => 'Manual',
                ]);

                $marked[] = $attendance;
            }

            return response()->json([
                'isSuccess' => true,
                'message'   => 'Absent employees processed successfully.',
                'marked'    => $marked,
                'skipped'   => $skipped,
            ]);
        } catch (\Exception $e) {

            return response()->json([
                'isSuccess' => false,
                'message'   => 'Failed to mark employees absent.',
                'error'     => $e->getMessage()
            ], 500);
        }
    }

    /**
     * Dashboard Summary
     */
    public function getAttendanceSummary($employeeId)
    {
        $today = Carbon::today();
        $weekStart = Carbon::now()->startOfWeek();
        $monthStart = Carbon::now()->startOfMonth();

        $thisWeekHours = Attendance::where('employee_id', $employeeId)
            ->whereBetween('clock_in', [$weekStart, $today])
            ->sum('hours_worked');

        $thisMonthHours = Attendance::where('employee_id', $employeeId)
            ->whereBetween('clock_in', [$monthStart, $today])
            ->sum('hours_worked');

        $attendanceRate = Attendance::where('employee_id', $employeeId)
            ->whereMonth('clock_in', $today->month)
            ->count();

        $onTimeRate = 95;

        $recent = Attendance::where('employee_id', $employeeId)
            ->orderBy('clock_in', 'desc')
            ->take(5)
            ->get();

        return response()->json([
            'today' => Attendance::where('employee_id', $employeeId)
                ->whereDate('clock_in', $today)
                ->first(),
            'thisWeekHours' => $thisWeekHours,
            'thisMonthHours' => $thisMonthHours,
            'attendanceRate' => $attendanceRate,
            'onTimeRate' => $onTimeRate,
            'recent' => $recent,
        ]);
    }



    public function getMyAttendance(Request $request)
    {
        try {
            $user = auth()->user();
            $employeeId = $user->id;

            $today = now()->toDateString();
            $weekStart = now()->startOfWeek();
            $monthStart = now()->startOfMonth();

            $todayRecord = Attendance::with('approvedAdjustment')
                ->where('employee_id', $employeeId)
                ->whereNull('clock_out')
                ->latest('clock_in')
                ->first();

            if ($todayRecord && $todayRecord->approvedAdjustment) {
                $todayRecord->clock_in = $todayRecord->approvedAdjustment->requested_clock_in;
                $todayRecord->clock_out = $todayRecord->approvedAdjustment->requested_clock_out;
            }

            $thisWeekHours = Attendance::where('employee_id', $employeeId)
                ->whereBetween('clock_in', [$weekStart, now()])
                ->sum('hours_worked');

            $thisMonthHours = Attendance::where('employee_id', $employeeId)
                ->whereBetween('clock_in', [$monthStart, now()])
                ->sum('hours_worked');

            $attendanceCount = Attendance::where('employee_id', $employeeId)
                ->whereMonth('clock_in', now()->month)
                ->count();

            $onTimeRate = 95; // placeholder

            // Pagination for recent attendance
            $perPage = $request->input('per_page', 31); // default 30
            $recentQuery = Attendance::with('approvedAdjustment')
                ->where('employee_id', $employeeId)
                ->orderBy('clock_in', 'desc');

            $recent = $recentQuery->paginate($perPage);

            $recent->getCollection()->transform(function ($attendance) {
                if ($attendance->approvedAdjustment) {
                    $attendance->clock_in = $attendance->approvedAdjustment->requested_clock_in;
                    $attendance->clock_out = $attendance->approvedAdjustment->requested_clock_out;
                }
                return $attendance;
            });

            return response()->json([
                'isSuccess' => true,
                'employee' => [
                    'id' => $employeeId,
                    'name' => $user->first_name . ' ' . $user->last_name,
                    'position' => $user->position->title ?? 'N/A',
                    'department' => $user->department->name ?? 'N/A',
                ],
                'todayRecord' => $todayRecord,
                'thisWeekHours' => $thisWeekHours,
                'thisMonthHours' => $thisMonthHours,
                'attendanceRate' => $attendanceCount,
                'onTimeRate' => $onTimeRate,
                'recentAttendance' => $recent->items(),
                'recentPagination' => [
                    'current_page' => $recent->currentPage(),
                    'per_page' => $recent->perPage(),
                    'total' => $recent->total(),
                    'last_page' => $recent->lastPage(),
                ],
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'isSuccess' => false,
                'message' => $e->getMessage(),
            ], 500);
        }
    }


    public function exportMyAttendanceCSV(Request $request)
    {
        try {

            $user = auth()->user();
            $employeeId = $user->id;

            $query = Attendance::with('approvedAdjustment')
                ->where('employee_id', $employeeId);

            // Filter by date
            if ($request->date) {
                $query->whereDate('clock_in', $request->date);
            }

            // Filter by month
            if ($request->month) {
                $query->whereMonth('clock_in', $request->month);
            }

            // Filter by year
            if ($request->year) {
                $query->whereYear('clock_in', $request->year);
            }

            // Filter by date range
            if ($request->start_date && $request->end_date) {
                $query->whereBetween('clock_in', [$request->start_date, $request->end_date]);
            }

            $attendances = $query->orderBy('clock_in', 'desc')->get();

            $fileName = 'my_attendance_report_' . now()->format('Ymd_His') . '.csv';

            $headers = [
                "Content-type" => "text/csv",
                "Content-Disposition" => "attachment; filename=$fileName",
                "Pragma" => "no-cache",
                "Cache-Control" => "must-revalidate, post-check=0, pre-check=0",
                "Expires" => "0"
            ];

            $columns = [
                'Date',
                'Clock In',
                'Clock Out',
                'Hours Worked',
                'Status'
            ];

            $callback = function () use ($attendances, $columns) {

                $file = fopen('php://output', 'w');
                fputcsv($file, $columns);

                foreach ($attendances as $attendance) {

                    // Use approved adjustment if exists
                    if ($attendance->approvedAdjustment) {
                        $clockIn = $attendance->approvedAdjustment->requested_clock_in;
                        $clockOut = $attendance->approvedAdjustment->requested_clock_out;
                    } else {
                        $clockIn = $attendance->clock_in;
                        $clockOut = $attendance->clock_out;
                    }

                    $carbonClockIn = $clockIn ? \Carbon\Carbon::parse($clockIn)->timezone('Asia/Manila') : null;
                    $carbonClockOut = $clockOut ? \Carbon\Carbon::parse($clockOut)->timezone('Asia/Manila') : null;

                    // Calculate hours worked if both clock-in and clock-out exist
                    $hoursWorked = ($carbonClockIn && $carbonClockOut)
                        ? $carbonClockOut->diffInHours($carbonClockIn)
                        : $attendance->hours_worked;

                    // Set status
                    $status = $attendance->status ?? 'N/A';

                    fputcsv($file, [
                        $carbonClockIn?->format('Y-m-d'),
                        $carbonClockIn?->format('h:i A'),
                        $carbonClockOut?->format('h:i A'),
                        $hoursWorked,
                        $status
                    ]);
                }

                fclose($file);
            };

            return response()->stream($callback, 200, $headers);
        } catch (\Exception $e) {

            return response()->json([
                'isSuccess' => false,
                'message' => $e->getMessage()
            ], 500);
        }
    }

    public function getMyMonthlyAbsences(Request $request)
    {
        // Validate input
        $request->validate([
            'month' => 'required|integer|min:1|max:12',
            'year'  => 'required|integer'
        ]);

        $user = auth()->user();

        // Start and end of the month
        $start = Carbon::create($request->year, $request->month, 1);
        $end   = $start->copy()->endOfMonth();

        $absentDates = [];

        // Loop through each day of the month
        for ($date = $start->copy(); $date <= $end; $date->addDay()) {

            // Skip weekends
            if ($date->isWeekend()) {
                continue;
            }

            // Skip future dates
            if ($date->gt(now())) {
                continue;
            }

            // Check if employee has attendance record for this day
            $attendanceExists = Attendance::where('employee_id', $user->id)
                ->whereDate('clock_in', $date)
                ->exists();

            // Check if employee has approved leave for this day
            $leaveExists = Leave::where('employee_id', $user->id)
                ->where('status', 'Approved')
                ->whereDate('start_date', '<=', $date)
                ->whereDate('end_date', '>=', $date)
                ->exists();

            // If neither attendance nor leave exists → absent
            if (!$attendanceExists && !$leaveExists) {
                $absentDates[] = $date->toDateString();
            }
        }

        return response()->json([
            'month' => $request->month,
            'year'  => $request->year,
            'absent_dates' => $absentDates,
            'total_absent' => count($absentDates)
        ]);
    }


    public function getMyLeaves(Request $request)
    {
        try {

            // ========================================
            // GET AUTHENTICATED EMPLOYEE
            // ========================================

            $user = auth()->user();

            if (!$user) {
                return response()->json([
                    'isSuccess' => false,
                    'message'   => 'Unauthenticated.',
                ], 401);
            }

            $employeeId = $user->id;


            // ========================================
            // FETCH MY LEAVE REQUESTS
            // ========================================

            $leaves = Leave::with([
                'leaveType'
            ])
                ->where('employee_id', $employeeId)
                ->where('is_archived', 0)
                ->orderBy('created_at', 'desc')
                ->get();


            // ========================================
            // FETCH MY ASSIGNED LEAVE TYPES / BALANCES
            // ========================================

            $leaveBalances = EmployeeLeaveType::with([
                'leaveType'
            ])
                ->where('employee_id', $employeeId)
                ->where('is_active', 1)
                ->where('is_archived', 0)
                ->get();


            // ========================================
            // RESPONSE
            // ========================================

            return response()->json([
                'isSuccess' => true,

                'leaves' => $leaves,

                'leave_balances' => $leaveBalances,

                'summary' => [
                    'total_leave_types' => $leaveBalances->count(),

                    'total_allocated_days' => $leaveBalances->sum('allocated_days'),

                    'total_used_days' => $leaveBalances->sum('used_days'),

                    'total_remaining_days' => $leaveBalances->sum('remaining_days'),

                    'total_leave_requests' => $leaves->count(),
                ],
            ], 200);
        } catch (\Exception $e) {

            return response()->json([
                'isSuccess' => false,
                'message'   => 'Failed to retrieve your leaves.',
                'error'     => $e->getMessage(),
            ], 500);
        }
    }

    //DTR ADJUSTMENTS
    public function requestAdjustment(Request $request, $attendanceId)
    {
        $request->validate([
            'adjusted_clock_in'  => 'nullable|date',
            'adjusted_clock_out' => 'nullable|date',
            'reason'             => 'required|string|max:255',
        ]);

        $attendance = Attendance::findOrFail($attendanceId);
        $employee = auth()->user();

        $adjustedClockIn = $request->adjusted_clock_in
            ? Carbon::parse($request->adjusted_clock_in)
            : null;

        $adjustedClockOut = $request->adjusted_clock_out
            ? Carbon::parse($request->adjusted_clock_out)
            : null;

        $existing = AttendanceAdjustment::where('attendance_id', $attendanceId)
            ->where('status', 'pending')
            ->first();

        if ($existing) {
            return response()->json([
                'message' => 'You already have a pending adjustment request for this attendance.'
            ], 400);
        }

        $adjustment = AttendanceAdjustment::create([
            'attendance_id'       => $attendance->id,
            'employee_id'         => $employee->id,
            'requested_clock_in'  => $adjustedClockIn,
            'requested_clock_out' => $adjustedClockOut,
            'reason'              => $request->reason,
            'status'              => 'pending',
        ]);

        // Send Email to HR
        Mail::to('hello@snlvirtualpartner.com')
            ->send(new AdjustmentRequestMail($attendance, $employee));

        return response()->json([
            'message'    => 'Adjustment request submitted successfully. HR has been notified.',
            'adjustment' => $adjustment
        ], 200);
    }


    public function getAdjustments(Request $request)
    {
        $perPage = $request->input('per_page', 10);
        $status = $request->input('status');
        $search = $request->input('search');

        $query = AttendanceAdjustment::with([
            'employee:id,profile_picture,first_name,last_name,email,department_id,position_id',
            'approvedAdjustment'
        ])
            ->where('status', '!=', 'missed')
            ->whereNull('requested_clock_date')
            ->orderBy('created_at', 'desc');

        if ($status) {
            $query->where('status', $status);
        }

        if ($search) {
            $query->whereHas('employee', function ($q) use ($search) {
                $q->where('first_name', 'like', "%{$search}%")
                    ->orWhere('last_name', 'like', "%{$search}%")
                    ->orWhere('email', 'like', "%{$search}%")
                    ->orWhere('employee_id', 'like', "%{$search}%");
            });
        }

        $adjustments = $query->paginate($perPage);

        $adjustments->getCollection()->transform(function ($adjustment) {

            $originalClockIn  = $adjustment->attendance->clock_in ?? null;
            $originalClockOut = $adjustment->attendance->clock_out ?? null;

            // default adjusted times = requested
            $adjustedClockIn  = $adjustment->requested_clock_in;
            $adjustedClockOut = $adjustment->requested_clock_out;

            // if approved adjustment exists, use approved values
            if ($adjustment->approvedAdjustment) {
                $adjustedClockIn  = $adjustment->approvedAdjustment->requested_clock_in;
                $adjustedClockOut = $adjustment->approvedAdjustment->requested_clock_out;
            }

            // Convert employee profile picture
            if ($adjustment->employee && $adjustment->employee->profile_picture) {
                $adjustment->employee->profile_picture = asset($adjustment->employee->profile_picture);
            }

            return [
                'id' => $adjustment->id,
                'employee' => $adjustment->employee,
                'date' => $adjustment->attendance->clock_in ?? null,
                'reason' => $adjustment->reason,
                'status' => $adjustment->status,

                'original_clock_in' => $originalClockIn,
                'original_clock_out' => $originalClockOut,

                'adjusted_clock_in' => $adjustedClockIn,
                'adjusted_clock_out' => $adjustedClockOut,

                'created_at' => $adjustment->created_at
            ];
        });

        return response()->json([
            'isSuccess' => true,
            'data' => $adjustments->items(),
            'pagination' => [
                'current_page' => $adjustments->currentPage(),
                'per_page' => $adjustments->perPage(),
                'total' => $adjustments->total(),
                'last_page' => $adjustments->lastPage(),
            ],
        ]);
    }

    public function getMissedAdjustments(Request $request)
    {
        $user = auth()->user();

        $perPage = $request->input('per_page', 10);
        $status  = $request->input('status');
        $search  = $request->input('search');

        $query = AttendanceAdjustment::with([
            'attendance',
            'employee:id,profile_picture,first_name,last_name,email,employee_id,department_id,position_id'
        ])
            ->whereNotNull('requested_clock_date')
            ->orderBy('created_at', 'desc');

        // Optional filter by status
        if (!empty($status)) {
            $query->where('status', $status);
        }

        // Optional search
        if (!empty($search)) {
            $query->whereHas('employee', function ($q) use ($search) {
                $q->where('first_name', 'like', "%{$search}%")
                    ->orWhere('last_name', 'like', "%{$search}%")
                    ->orWhere('email', 'like', "%{$search}%")
                    ->orWhere('employee_id', 'like', "%{$search}%");
            });
        }

        $adjustments = $query->paginate($perPage);

        // Transform response
        $adjustments->getCollection()->transform(function ($adjustment) {

            if ($adjustment->employee && $adjustment->employee->profile_picture) {
                $adjustment->employee->profile_picture = asset($adjustment->employee->profile_picture);
            }

            return $adjustment;
        });

        return response()->json([
            'isSuccess' => true,
            'data' => $adjustments->items(),
            'pagination' => [
                'current_page' => $adjustments->currentPage(),
                'per_page'     => $adjustments->perPage(),
                'total'        => $adjustments->total(),
                'last_page'    => $adjustments->lastPage(),
            ],
        ]);
    }

    public function approveAdjustment(Request $request, $adjustmentId)
    {
        $request->validate([
            'status' => 'required|in:approved,rejected',
        ]);


        $adjustment = AttendanceAdjustment::findOrFail($adjustmentId);

        if ($adjustment->status !== 'pending') {
            return response()->json([
                'message' => 'This adjustment has already been processed.'
            ], 400);
        }
        // Fetch attendance if exists
        $attendance = $adjustment->attendance_id
            ? Attendance::find($adjustment->attendance_id)
            : null;

        // If HR approves
        if ($request->status === 'approved') {

            // Create attendance if missing
            if (!$attendance) {
                $attendance = Attendance::create([
                    'employee_id' => $adjustment->employee_id,
                    'clock_in' => $adjustment->requested_clock_in,
                    'clock_out' => $adjustment->requested_clock_out,
                    'status' => 'Present',
                    'method' => 'manual',
                ]);

                // Link adjustment to the new attendance
                $adjustment->attendance_id = $attendance->id;
            }

            // Save original values if not set
            if (!$attendance->original_clock_in) {
                $attendance->original_clock_in  = $attendance->clock_in;
            }
            if (!$attendance->original_clock_out) {
                $attendance->original_clock_out = $attendance->clock_out;
            }

            // Apply requested clock-in/out
            if ($adjustment->requested_clock_date) {
                if ($adjustment->requested_clock_in) {
                    $attendance->clock_in = Carbon::parse($adjustment->requested_clock_date)
                        ->setTimeFrom(Carbon::parse($adjustment->requested_clock_in));
                }
                if ($adjustment->requested_clock_out) {
                    $attendance->clock_out = Carbon::parse($adjustment->requested_clock_date)
                        ->setTimeFrom(Carbon::parse($adjustment->requested_clock_out));
                }
            } else {
                if ($adjustment->requested_clock_in) {
                    $attendance->clock_in = $adjustment->requested_clock_in;
                }
                if ($adjustment->requested_clock_out) {
                    $attendance->clock_out = $adjustment->requested_clock_out;
                }
            }

            // Recalculate worked hours
            if ($attendance->clock_in && $attendance->clock_out) {
                $clockIn  = Carbon::parse($attendance->clock_in);
                $clockOut = Carbon::parse($attendance->clock_out);

                // Handle overnight shifts
                if ($clockOut->lessThan($clockIn)) {
                    $clockOut->addDay();
                }

                $minutes = $clockIn->diffInMinutes($clockOut);
                $attendance->hours_worked = round($minutes / 60, 2); // decimal hours
            }

            $attendance->status = 'Present';
            $attendance->adjusted_by = auth()->id();
            $attendance->save();
        }

        // Update adjustment record
        $adjustment->status = $request->status;
        $adjustment->reviewed_by = auth()->id();
        $adjustment->reviewed_at = now();
        $adjustment->save();

        return response()->json([
            'message'    => 'Adjustment ' . $request->status,
            'attendance' => $attendance->fresh(),
            'adjustment' => $adjustment
        ], 200);
    }




    public function rejectAdjustment(Request $request, $adjustmentId)
    {
        $adjustment = AttendanceAdjustment::findOrFail($adjustmentId);

        $adjustment->status = 'rejected';

        $adjustment->update([
            'status'      => 'rejected',
            'reviewed_by' => auth()->id(),
            'reviewed_at' => now(),
        ]);

        return response()->json([
            'message'    => 'Adjustment request rejected successfully.',
            'adjustment' => $adjustment
        ], 200);
    }





    public function getMyAdjustments(Request $request)
    {
        try {
            $employeeId = auth()->id();

            $adjustments = AttendanceAdjustment::with([
                'attendance',
                'employee:id,first_name,last_name,employee_id'
            ])
                ->where('employee_id', $employeeId)
                ->orderBy('created_at', 'desc')
                ->get();

            return response()->json([
                'isSuccess' => true,
                'adjustments' => $adjustments,
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'isSuccess' => false,
                'message' => $e->getMessage(),
            ], 500);
        }
    }



    //Request Leave



    public function requestLeave(Request $request)
    {
        try {
            // ========================================
            // AUTHENTICATED EMPLOYEE
            // ========================================
            $employee = $request->user();

            if (!$employee) {
                return response()->json([
                    'isSuccess' => false,
                    'message' => 'Unauthenticated.',
                ], 401);
            }

            if ($employee->is_archived) {
                return response()->json([
                    'isSuccess' => false,
                    'message' => 'Your employee account has been archived.',
                ], 403);
            }

            // ========================================
            // VALIDATION
            // ========================================
            $validated = $request->validate([
                'leave_type_id' => 'required|exists:leave_types,id',
                'start_date' => 'required|date',
                'end_date' => 'required|date|after_or_equal:start_date',
                'reason' => 'nullable|string|max:500',
            ]);

            // ========================================
            // FETCH ACTIVE LEAVE TYPE
            // ========================================
            $leaveType = LeaveType::where('id', $validated['leave_type_id'])
                ->where('is_active', 1)
                ->where('is_archived', 0)
                ->first();

            if (!$leaveType) {
                return response()->json([
                    'isSuccess' => false,
                    'message' => 'The selected leave type is not available.',
                ], 422);
            }

            // ========================================
            // CALCULATE WORKING DAYS
            // MONDAY TO FRIDAY
            // ========================================
            $startDate = Carbon::parse($validated['start_date']);
            $endDate = Carbon::parse($validated['end_date']);

            $days = 0;
            $currentDate = $startDate->copy();

            while ($currentDate->lte($endDate)) {
                if ($currentDate->isWeekday()) {
                    $days++;
                }

                $currentDate->addDay();
            }

            if ($days <= 0) {
                return response()->json([
                    'isSuccess' => false,
                    'message' => 'The selected leave dates contain no working days.',
                ], 422);
            }

            // ========================================
            // PROCESS LEAVE REQUEST
            // ========================================
            $result = DB::transaction(function () use (
                $employee,
                $leaveType,
                $validated,
                $days
            ) {

                // ========================================
                // CHECK EMPLOYEE LEAVE ASSIGNMENT
                // ========================================
                $employeeLeave = EmployeeLeaveType::where(
                    'employee_id',
                    $employee->id
                )
                    ->where('leave_type_id', $leaveType->id)
                    ->where('is_archived', 0)
                    ->lockForUpdate()
                    ->first();

                if (!$employeeLeave) {
                    return [
                        'error' => true,
                        'status' => 422,
                        'message' => 'This leave type has not been assigned to your account.',
                    ];
                }

                if ((int) $employeeLeave->is_active !== 1) {
                    return [
                        'error' => true,
                        'status' => 422,
                        'message' => 'This leave type is currently inactive for your account.',
                    ];
                }

                // ========================================
                // GET AVAILABLE LEAVE BALANCE
                // ========================================
                $balanceGroup = $leaveType->balance_group;

                if (!empty($balanceGroup)) {

                    // ------------------------------------
                    // SHARED BALANCE
                    // Example: SIL and Sick Leave
                    // ------------------------------------
                    $sharedBalance = DB::table('employee_leave_balances')
                        ->where('employee_id', $employee->id)
                        ->where('balance_group', $balanceGroup)
                        ->where('is_archived', 0)
                        ->lockForUpdate()
                        ->first();

                    if (!$sharedBalance) {
                        return [
                            'error' => true,
                            'status' => 422,
                            'message' => 'Your shared leave balance has not been initialized. Please contact HR.',
                        ];
                    }

                    $allocatedDays = (float) $sharedBalance->allocated_days;
                    $usedDays = (float) $sharedBalance->used_days;
                    $remainingDays = (float) $sharedBalance->remaining_days;

                    // Get all leave types belonging to this group
                    $sharedLeaveTypeIds = LeaveType::where(
                        'balance_group',
                        $balanceGroup
                    )
                        ->where('is_archived', 0)
                        ->pluck('id')
                        ->toArray();

                    // Count pending requests from all leave types
                    // in this shared balance group
                    $pendingDays = Leave::where('employee_id', $employee->id)
                        ->where('is_archived', 0)
                        ->where('status', 'Pending')
                        ->whereIn('leave_type_id', $sharedLeaveTypeIds)
                        ->sum('total_days');
                } else {

                    // ------------------------------------
                    // NORMAL INDIVIDUAL BALANCE
                    // ------------------------------------
                    $allocatedDays = (float) $employeeLeave->allocated_days;
                    $usedDays = (float) $employeeLeave->used_days;
                    $remainingDays = (float) $employeeLeave->remaining_days;

                    // Count pending requests for this leave type
                    $pendingDays = Leave::where('employee_id', $employee->id)
                        ->where('leave_type_id', $leaveType->id)
                        ->where('is_archived', 0)
                        ->where('status', 'Pending')
                        ->sum('total_days');
                }

                // ========================================
                // CALCULATE ACTUAL AVAILABLE BALANCE
                // ========================================
                $availableDays = max(0, $remainingDays - (float) $pendingDays);

                if ($availableDays <= 0) {
                    return [
                        'error' => true,
                        'status' => 422,
                        'message' => 'You have no available leave balance for this leave type.',
                        'remaining_days' => $remainingDays,
                        'pending_days' => (float) $pendingDays,
                    ];
                }

                // ========================================
                // CHECK REQUESTED DAYS
                // ========================================
                if ($days > $availableDays) {
                    return [
                        'error' => true,
                        'status' => 422,
                        'message' => "You only have {$availableDays} available day(s) after pending requests.",
                        'allocated_days' => $allocatedDays,
                        'used_days' => $usedDays,
                        'remaining_days' => $remainingDays,
                        'pending_days' => (float) $pendingDays,
                        'available_days' => $availableDays,
                        'requested_days' => $days,
                    ];
                }

                // ========================================
                // PREVENT OVERLAPPING PENDING / APPROVED
                // ========================================
                $overlappingLeave = Leave::where(
                    'employee_id',
                    $employee->id
                )
                    ->where('is_archived', 0)
                    ->whereIn('status', ['Pending', 'Approved'])
                    ->where('start_date', '<=', $validated['end_date'])
                    ->where('end_date', '>=', $validated['start_date'])
                    ->first();

                if ($overlappingLeave) {
                    return [
                        'error' => true,
                        'status' => 422,
                        'message' => 'You already have a pending or approved leave that overlaps with these dates.',
                        'existing_leave' => $overlappingLeave,
                    ];
                }

                // ========================================
                // CREATE LEAVE REQUEST
                // ========================================
                $leave = Leave::create([
                    'employee_id' => $employee->id,
                    'leave_type_id' => $leaveType->id,
                    'start_date' => $validated['start_date'],
                    'end_date' => $validated['end_date'],
                    'reason' => $validated['reason'] ?? null,
                    'total_days' => $days,
                    'status' => 'Pending',
                    'is_archived' => 0,
                    'is_paid' => 1,
                ]);

                return [
                    'error' => false,
                    'leave' => $leave,
                    'balance' => [
                        'balance_group' => $balanceGroup,
                        'allocated_days' => $allocatedDays,
                        'used_days' => $usedDays,
                        'remaining_days' => $remainingDays,
                        'pending_days' => (float) $pendingDays + $days,
                        'available_days' => max(0, $availableDays - $days),
                    ],
                ];
            });

            // ========================================
            // HANDLE TRANSACTION VALIDATION ERRORS
            // ========================================
            if ($result['error']) {
                return response()->json([
                    'isSuccess' => false,
                    'message' => $result['message'],
                    'data' => $result,
                ], $result['status']);
            }

            $leave = $result['leave'];

            // ========================================
            // SEND EMAIL NOTIFICATION
            // ========================================
            try {
                $employeeName = trim(
                    ($employee->first_name ?? '') . ' ' .
                        ($employee->last_name ?? '')
                );

                if ($employeeName === '') {
                    $employeeName = $employee->name
                        ?? "Employee #{$employee->id}";
                }

                $reason = $validated['reason'] ?? 'No reason provided.';

                $startFormatted = Carbon::parse(
                    $validated['start_date']
                )->format('F d, Y');

                $endFormatted = Carbon::parse(
                    $validated['end_date']
                )->format('F d, Y');

                $subject = "New Leave Request - {$employeeName}";

                $message = "
Hello HR Team,

A new leave request has been submitted through the HRIS.

EMPLOYEE DETAILS
------------------------------
Employee Name: {$employeeName}
Employee ID: {$employee->id}

LEAVE DETAILS
------------------------------
Leave Type: {$leaveType->leave_name}
Start Date: {$startFormatted}
End Date: {$endFormatted}
Total Working Days: {$days}
Reason: {$reason}
Status: Pending

Please log in to the HRIS to review this leave request.

This is an automated notification from the SNL Virtual Partner HRIS.
";

                Mail::raw($message, function ($mail) use ($subject) {
                    $mail->to('hello@snlvirtualpartner.com')
                        ->subject($subject);
                });

                Log::info(
                    "Leave notification email sent for employee ID {$employee->id}"
                );
            } catch (Exception $mailException) {

                Log::error(
                    'Leave notification email failed: ' .
                        $mailException->getMessage()
                );
            }

            // ========================================
            // LOG REQUEST
            // ========================================
            Log::info(
                "Leave request created for employee ID {$employee->id} " .
                    "({$days} working day(s), {$leaveType->leave_name})"
            );

            // ========================================
            // SUCCESS RESPONSE
            // ========================================
            return response()->json([
                'isSuccess' => true,
                'message' => 'Leave request submitted successfully.',
                'leave' => $leave,
                'balance' => $result['balance'],
            ], 201);
        } catch (ValidationException $e) {

            return response()->json([
                'isSuccess' => false,
                'message' => 'The given data was invalid.',
                'errors' => $e->errors(),
            ], 422);
        } catch (Exception $e) {

            Log::error(
                'Error submitting leave request: ' . $e->getMessage()
            );

            return response()->json([
                'isSuccess' => false,
                'message' => 'Failed to submit leave request.',
                'error' => $e->getMessage(),
            ], 500);
        }
    }








    //HELPERS
    private function saveFileToPublic($fileInput, $prefix)
    {
        $directory = public_path('hris_files');
        if (!file_exists($directory)) {
            mkdir($directory, 0755, true);
        }

        $saveSingleFile = function ($file) use ($directory, $prefix) {
            $filename = $prefix . '_' . uniqid() . '.' . $file->getClientOriginalExtension();
            $file->move($directory, $filename);
            return 'hris_files/' . $filename;
        };

        //  Case 1: Multiple files
        if (is_array($fileInput)) {
            $paths = [];
            foreach ($fileInput as $file) {
                $paths[] = $saveSingleFile($file);
            }
            return $paths; // Return array of paths
        }

        // Case 2: Single file
        if ($fileInput instanceof UploadedFile) {
            return $saveSingleFile($fileInput);
        }

        return null;
    }


    /**
     * Match uploaded face with stored employee faces.
     * This is a placeholder: you must integrate a real face recognition system.
     *
     * @param UploadedFile $uploadedFile
     * @return Employee|null
     */
    private function matchFace(UploadedFile $uploadedFile)
    {
        // Get all employees that have a face_id set
        $employees = Employee::whereNotNull('face_id')->get();

        foreach ($employees as $employee) {
            // Check if that face_id exists in employee_faces
            $faceExists = EmployeeFace::where('id', $employee->face_id)->exists();

            if ($faceExists) {
                return $employee; // Employee recognized
            }
        }

        return null; // No match found
    }




    /**
     * Dummy face comparison function
     * Replace this with actual comparison logic using a Python/AI service or OpenCV
     */
    private function isSameFace($img1Path, $img2Path)
    {
        // Placeholder: In practice, call a face recognition API here
        // For testing, you can match filenames or use a hash as dummy
        return md5_file($img1Path) === md5_file($img2Path);
    }
}
