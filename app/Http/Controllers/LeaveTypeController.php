<?php

namespace App\Http\Controllers;

use App\Models\LeaveType;
use App\Models\Employee;
use App\Models\EmployeeLeaveType;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class LeaveTypeController extends Controller
{
    // ================================
    // Get All Active Leave Types
    // ================================

    public function getAllLeaveTypes(Request $request)
    {
        $perPage = $request->input('per_page', 10);

        $leaveTypes = LeaveType::where('is_archived', 0)
            ->with([
                'employeeLeaveTypes' => function ($query) {
                    $query->where('is_archived', 0)
                        ->where('is_active', 1)
                        ->with([
                            'employee'
                        ]);
                }
            ])
            ->paginate($perPage);

        if ($leaveTypes->isEmpty()) {
            return response()->json([
                'isSuccess' => false,
                'message'   => 'No active leave types found.',
            ], 404);
        }

        return response()->json([
            'isSuccess'   => true,
            'leave_types' => $leaveTypes->items(),
            'pagination'  => [
                'current_page' => $leaveTypes->currentPage(),
                'per_page'     => $leaveTypes->perPage(),
                'total'        => $leaveTypes->total(),
                'last_page'    => $leaveTypes->lastPage(),
            ],
        ]);
    }
    // ================================
    // Get Single Leave Type by ID
    // ================================

    public function getLeaveTypeById($id)
    {
        $leaveType = LeaveType::where('id', $id)
            ->where('is_archived', 0)
            ->first();

        if (!$leaveType) {
            return response()->json([
                'isSuccess' => false,
                'message'   => 'Leave type not found or archived.',
            ], 404);
        }

        return response()->json([
            'isSuccess'  => true,
            'leave_type' => $leaveType,
        ]);
    }

    // ================================
    // Create Leave Type
    // ================================


    public function createLeaveType(Request $request)
    {
        try {

            // ========================================
            // VALIDATION
            // ========================================

            $validated = $request->validate([
                'leave_name' => 'required|string|max:150|unique:leave_types,leave_name',
                'balance_group' => 'nullable|string|max:100',
                'description' => 'nullable|string',
                'max_days' => 'required|integer|min:1',
                'is_paid' => 'required|boolean',
                'is_active' => 'nullable|boolean',

                // Employee assignments
                'employees' => 'nullable|array',
                'employees.*.employee_id' => 'required|integer|distinct|exists:employees,id',
                'employees.*.allocated_days' => 'required|numeric|min:0',
            ]);

            DB::beginTransaction();

            // ========================================
            // CREATE LEAVE TYPE
            // ========================================

            $leaveType = LeaveType::create([
                'leave_name' => $validated['leave_name'],
                'balance_group' => $validated['balance_group'] ?? null,
                'description' => $validated['description'] ?? null,
                'max_days' => $validated['max_days'],
                'is_paid' => $validated['is_paid'],
                'is_active' => $validated['is_active'] ?? 1,
                'is_archived' => 0,
            ]);

            $assignedEmployees = [];

            // ========================================
            // ASSIGN EMPLOYEES
            // ========================================

            foreach ($validated['employees'] ?? [] as $employeeData) {

                // ----------------------------------------
                // CHECK EMPLOYEE
                // ----------------------------------------

                $employee = Employee::where('id', $employeeData['employee_id'])
                    ->where('is_archived', 0)
                    ->where('is_active', 1)
                    ->first();

                if (!$employee) {

                    DB::rollBack();

                    return response()->json([
                        'isSuccess' => false,
                        'message' => 'Employee is inactive, archived, or does not exist.',
                        'employee_id' => $employeeData['employee_id'],
                    ], 404);
                }

                // ----------------------------------------
                // CHECK DUPLICATE ASSIGNMENT
                // ----------------------------------------

                $existingAssignment = EmployeeLeaveType::where(
                    'employee_id',
                    $employee->id
                )
                    ->where('leave_type_id', $leaveType->id)
                    ->where('is_archived', 0)
                    ->first();

                if ($existingAssignment) {

                    DB::rollBack();

                    return response()->json([
                        'isSuccess' => false,
                        'message' => 'Employee is already assigned to this leave type.',
                        'employee_id' => $employee->id,
                        'leave_type_id' => $leaveType->id,
                    ], 409);
                }

                $allocatedDays = (float) $employeeData['allocated_days'];

                // ========================================
                // SHARED BALANCE HANDLING
                // ========================================

                if (!empty($leaveType->balance_group)) {

                    // ----------------------------------------
                    // FIND EXISTING SHARED BALANCE
                    // ----------------------------------------

                    $sharedBalance = DB::table('employee_leave_balances')
                        ->where('employee_id', $employee->id)
                        ->where('balance_group', $leaveType->balance_group)
                        ->where('is_archived', 0)
                        ->lockForUpdate()
                        ->first();

                    // ----------------------------------------
                    // CREATE SHARED BALANCE IF NOT EXISTS
                    // ----------------------------------------

                    if (!$sharedBalance) {

                        /*
                     * Check existing assignments belonging
                     * to the same balance group.
                     *
                     * This preserves previously used leave days
                     * when converting existing assignments.
                     */

                        $existingGroupAssignments = EmployeeLeaveType::where(
                            'employee_id',
                            $employee->id
                        )
                            ->where('is_archived', 0)
                            ->where('is_active', 1)
                            ->whereHas('leaveType', function ($query) use ($leaveType) {
                                $query->where(
                                    'balance_group',
                                    $leaveType->balance_group
                                )
                                    ->where('is_archived', 0);
                            })
                            ->get();

                        if ($existingGroupAssignments->isNotEmpty()) {

                            // Use one shared allocation, not the sum
                            // of duplicated individual allocations.

                            $sharedAllocatedDays = (float) $existingGroupAssignments
                                ->max('allocated_days');

                            // Combine actual usage across leave types.
                            $sharedUsedDays = (float) $existingGroupAssignments
                                ->sum('used_days');

                            $sharedRemainingDays = max(
                                0,
                                $sharedAllocatedDays - $sharedUsedDays
                            );
                        } else {

                            // First leave type in this balance group.

                            $sharedAllocatedDays = $allocatedDays;
                            $sharedUsedDays = 0;
                            $sharedRemainingDays = $allocatedDays;
                        }

                        // ----------------------------------------
                        // SAVE SHARED BALANCE
                        // ----------------------------------------

                        $balanceId = DB::table('employee_leave_balances')
                            ->insertGetId([
                                'employee_id' => $employee->id,
                                'leave_type_id' => $leaveType->id,
                                'balance_group' => $leaveType->balance_group,
                                'allocated_days' => $sharedAllocatedDays,
                                'used_days' => $sharedUsedDays,
                                'remaining_days' => $sharedRemainingDays,
                                'created_at' => now(),
                                'updated_at' => now(),
                                'is_archived' => 0,
                            ]);

                        $sharedBalance = DB::table('employee_leave_balances')
                            ->where('id', $balanceId)
                            ->first();
                    }

                    // ----------------------------------------
                    // USE EXISTING SHARED BALANCE
                    // ----------------------------------------

                    $allocatedDays = (float) $sharedBalance->allocated_days;
                    $usedDays = (float) $sharedBalance->used_days;
                    $remainingDays = (float) $sharedBalance->remaining_days;

                    // ----------------------------------------
                    // SYNCHRONIZE EXISTING ASSIGNMENTS
                    // ----------------------------------------

                    EmployeeLeaveType::where('employee_id', $employee->id)
                        ->where('is_archived', 0)
                        ->where('is_active', 1)
                        ->whereHas('leaveType', function ($query) use ($leaveType) {
                            $query->where(
                                'balance_group',
                                $leaveType->balance_group
                            )
                                ->where('is_archived', 0);
                        })
                        ->update([
                            'allocated_days' => $allocatedDays,
                            'used_days' => $usedDays,
                            'remaining_days' => $remainingDays,
                            'updated_at' => now(),
                        ]);
                } else {

                    // ========================================
                    // NORMAL INDIVIDUAL LEAVE BALANCE
                    // ========================================

                    $usedDays = 0;
                    $remainingDays = $allocatedDays;
                }

                // ========================================
                // CREATE EMPLOYEE LEAVE ASSIGNMENT
                // ========================================

                $employeeLeaveType = EmployeeLeaveType::create([
                    'employee_id' => $employee->id,
                    'leave_type_id' => $leaveType->id,
                    'allocated_days' => $allocatedDays,
                    'used_days' => $usedDays,
                    'remaining_days' => $remainingDays,
                    'is_active' => 1,
                    'is_archived' => 0,
                ]);

                // ----------------------------------------
                // LOAD RELATIONSHIPS
                // ----------------------------------------

                $employeeLeaveType->load([
                    'employee',
                    'leaveType',
                ]);

                $assignedEmployees[] = $employeeLeaveType;
            }

            // ========================================
            // COMMIT TRANSACTION
            // ========================================

            DB::commit();

            return response()->json([
                'isSuccess' => true,
                'message' => 'Leave type created successfully.',
                'leave_type' => $leaveType,
                'assigned_employees' => $assignedEmployees,
                'assignment_count' => count($assignedEmployees),
            ], 201);
        } catch (\Illuminate\Validation\ValidationException $e) {

            if (DB::transactionLevel() > 0) {
                DB::rollBack();
            }

            return response()->json([
                'isSuccess' => false,
                'message' => 'Validation failed.',
                'errors' => $e->errors(),
            ], 422);
        } catch (\Exception $e) {

            if (DB::transactionLevel() > 0) {
                DB::rollBack();
            }

            return response()->json([
                'isSuccess' => false,
                'message' => 'Failed to create leave type.',
                'error' => $e->getMessage(),
            ], 500);
        }
    }



    // ================================
    // Update Leave Type
    // ================================

    public function updateLeaveType(Request $request, $id)
    {
        $leaveType = LeaveType::where('id', $id)
            ->where('is_archived', 0)
            ->first();

        if (!$leaveType) {
            return response()->json([
                'isSuccess' => false,
                'message'   => 'Leave type not found or archived.',
            ], 404);
        }

        try {

            $validated = $request->validate([

                // ========================================
                // LEAVE TYPE
                // ========================================

                'leave_name' => [
                    'sometimes',
                    'string',
                    'max:150',
                    'unique:leave_types,leave_name,' . $id,
                ],

                'description' => 'nullable|string',

                'max_days' => 'sometimes|integer|min:1',

                'is_paid' => 'sometimes|boolean',

                'is_active' => 'sometimes|boolean',


                // ========================================
                // EMPLOYEE ASSIGNMENTS
                // ========================================

                'employees' => 'sometimes|array',

                'employees.*.employee_id' => [
                    'required',
                    'integer',
                    'exists:employees,id',
                ],

                'employees.*.allocated_days' => [
                    'required',
                    'numeric',
                    'min:0',
                ],
            ]);


            DB::beginTransaction();


            // ========================================
            // UPDATE LEAVE TYPE
            // ========================================

            $leaveTypeData = [];

            if (array_key_exists('leave_name', $validated)) {
                $leaveTypeData['leave_name'] = $validated['leave_name'];
            }

            if (array_key_exists('description', $validated)) {
                $leaveTypeData['description'] = $validated['description'];
            }

            if (array_key_exists('max_days', $validated)) {
                $leaveTypeData['max_days'] = $validated['max_days'];
            }

            if (array_key_exists('is_paid', $validated)) {
                $leaveTypeData['is_paid'] = $validated['is_paid'];
            }

            if (array_key_exists('is_active', $validated)) {
                $leaveTypeData['is_active'] = $validated['is_active'];
            }

            if (!empty($leaveTypeData)) {
                $leaveType->update($leaveTypeData);
            }


            // ========================================
            // UPDATE EMPLOYEE ASSIGNMENTS
            // ========================================

            $assignedEmployees = [];

            if (array_key_exists('employees', $validated)) {

                /*
            |--------------------------------------------------------------------------
            | Get employee IDs submitted by the frontend
            |--------------------------------------------------------------------------
            |
            | These are the employees who are still checked/assigned.
            |
            */

                $submittedEmployeeIds = collect($validated['employees'])
                    ->pluck('employee_id')
                    ->unique()
                    ->values()
                    ->toArray();


                // ========================================
                // ARCHIVE REMOVED EMPLOYEES
                // ========================================

                /*
            |--------------------------------------------------------------------------
            | Any existing assignment that is NOT included
            | in the submitted employee list will be archived.
            |--------------------------------------------------------------------------
            */

                EmployeeLeaveType::where('leave_type_id', $leaveType->id)
                    ->where('is_archived', 0)
                    ->when(
                        count($submittedEmployeeIds) > 0,
                        function ($query) use ($submittedEmployeeIds) {
                            $query->whereNotIn('employee_id', $submittedEmployeeIds);
                        },
                        function ($query) {
                            // If employees is an empty array,
                            // archive ALL assignments.
                            $query->whereNotNull('employee_id');
                        }
                    )
                    ->update([
                        'is_active' => 0,
                        'is_archived' => 1,
                    ]);


                // ========================================
                // CREATE / UPDATE CHECKED EMPLOYEES
                // ========================================

                foreach ($validated['employees'] as $employeeData) {

                    // ----------------------------------------
                    // Check Employee
                    // ----------------------------------------

                    $employee = Employee::where(
                        'id',
                        $employeeData['employee_id']
                    )
                        ->where('is_archived', 0)
                        ->where('is_active', 1)
                        ->first();

                    if (!$employee) {

                        DB::rollBack();

                        return response()->json([
                            'isSuccess' => false,
                            'message'   => 'Employee is inactive, archived, or does not exist.',
                            'employee_id' => $employeeData['employee_id'],
                        ], 404);
                    }


                    // ----------------------------------------
                    // Find Existing Assignment
                    // ----------------------------------------

                    $employeeLeaveType = EmployeeLeaveType::where(
                        'employee_id',
                        $employee->id
                    )
                        ->where('leave_type_id', $leaveType->id)
                        ->first();


                    // ========================================
                    // EXISTING ASSIGNMENT
                    // ========================================

                    if ($employeeLeaveType) {

                        /*
                    |--------------------------------------------------------------------------
                    | Preserve used days.
                    |
                    | If the employee was previously archived and
                    | gets checked again, restore the assignment.
                    |--------------------------------------------------------------------------
                    */

                        $usedDays = $employeeLeaveType->used_days ?? 0;

                        $allocatedDays = $employeeData['allocated_days'];

                        $remainingDays = max(
                            0,
                            $allocatedDays - $usedDays
                        );


                        $employeeLeaveType->update([
                            'allocated_days' => $allocatedDays,
                            'used_days' => $usedDays,
                            'remaining_days' => $remainingDays,
                            'is_active' => 1,
                            'is_archived' => 0,
                        ]);
                    }


                    // ========================================
                    // NEW ASSIGNMENT
                    // ========================================

                    else {

                        $employeeLeaveType = EmployeeLeaveType::create([
                            'employee_id' => $employee->id,
                            'leave_type_id' => $leaveType->id,
                            'allocated_days' => $employeeData['allocated_days'],
                            'used_days' => 0,
                            'remaining_days' => $employeeData['allocated_days'],
                            'is_active' => 1,
                            'is_archived' => 0,
                        ]);
                    }


                    // ----------------------------------------
                    // Load Relationships
                    // ----------------------------------------

                    $employeeLeaveType->load([
                        'employee',
                        'leaveType',
                    ]);

                    $assignedEmployees[] = $employeeLeaveType;
                }
            }


            // ========================================
            // COMMIT TRANSACTION
            // ========================================

            DB::commit();


            // Refresh
            $leaveType->refresh();


            // ========================================
            // RESPONSE
            // ========================================

            return response()->json([
                'isSuccess' => true,
                'message'   => 'Leave type updated successfully.',
                'leave_type' => $leaveType,
                'assigned_employees' => $assignedEmployees,
                'assignment_count' => count($assignedEmployees),
            ], 200);
        } catch (\Illuminate\Validation\ValidationException $e) {

            return response()->json([
                'isSuccess' => false,
                'message'   => 'Validation failed.',
                'errors'    => $e->errors(),
            ], 422);
        } catch (\Exception $e) {

            DB::rollBack();

            return response()->json([
                'isSuccess' => false,
                'message'   => 'Failed to update leave type.',
                'error'     => $e->getMessage(),
            ], 500);
        }
    }





    // ================================
    // Get All Employees Leave Balances
    // ================================

    public function getAllEmployeeLeaveBalances(Request $request)
    {
        try {

            $perPage = $request->input('per_page', 10);

            // ========================================
            // GET ACTIVE EMPLOYEES WITH LEAVE BALANCES
            // ========================================

            $employees = Employee::where('is_archived', 0)
                ->where('is_active', 1)
                ->with([
                    'employeeLeaveTypes' => function ($query) {
                        $query->where('is_archived', 0)
                            ->where('is_active', 1)
                            ->with([
                                'leaveType'
                            ]);
                    }
                ])
                ->paginate($perPage);


            // ========================================
            // FORMAT EMPLOYEE DATA
            // ========================================

            $employees->getCollection()->transform(function ($employee) {

                $leaveBalances = $employee->employeeLeaveTypes
                    ->map(function ($employeeLeaveType) {

                        return [
                            'employee_leave_type_id' => $employeeLeaveType->id,

                            'leave_type_id' => $employeeLeaveType->leave_type_id,

                            'leave_name' => $employeeLeaveType->leaveType
                                ? $employeeLeaveType->leaveType->leave_name
                                : null,

                            'allocated_days' => (float) $employeeLeaveType->allocated_days,

                            'used_days' => (float) $employeeLeaveType->used_days,

                            'remaining_days' => (float) $employeeLeaveType->remaining_days,

                            'is_paid' => $employeeLeaveType->leaveType
                                ? (bool) $employeeLeaveType->leaveType->is_paid
                                : false,
                        ];
                    })
                    ->values();


                return [
                    'id' => $employee->id,

                    'employee_id' => $employee->employee_id,

                    'first_name' => $employee->first_name,

                    'last_name' => $employee->last_name,

                    'leave_balances' => $leaveBalances,

                    'summary' => [
                        'total_leave_types' => $leaveBalances->count(),

                        'total_allocated_days' => $leaveBalances
                            ->sum('allocated_days'),

                        'total_used_days' => $leaveBalances
                            ->sum('used_days'),

                        'total_remaining_days' => $leaveBalances
                            ->sum('remaining_days'),
                    ],
                ];
            });


            // ========================================
            // RESPONSE
            // ========================================

            return response()->json([
                'isSuccess' => true,

                'message' => 'Employee leave balances retrieved successfully.',

                'data' => $employees->items(),

                'pagination' => [
                    'current_page' => $employees->currentPage(),
                    'per_page' => $employees->perPage(),
                    'total' => $employees->total(),
                    'last_page' => $employees->lastPage(),
                ],
            ], 200);
        } catch (\Exception $e) {

            return response()->json([
                'isSuccess' => false,
                'message' => 'Failed to retrieve employee leave balances.',
                'error' => $e->getMessage(),
            ], 500);
        }
    }







    public function getEmployeeLeaveBalance(Request $request, $employeeId)
    {
        try {
            $employee = Employee::where('id', $employeeId)
                ->where('is_archived', 0)
                ->where('is_active', 1)
                ->with([
                    'employeeLeaveTypes' => function ($query) {
                        $query->where('is_archived', 0)
                            ->where('is_active', 1)
                            ->with('leaveType');
                    }
                ])
                ->first();

            if (!$employee) {
                return response()->json([
                    'isSuccess' => false,
                    'message' => 'Employee not found.'
                ], 404);
            }

            // Retrieve all leave requests belonging to this employee.
            $leaveHistory = DB::table('leaves')
                ->where('employee_id', $employee->id)
                ->where('is_archived', 0)
                ->orderBy('start_date', 'desc')
                ->get();

            // Prepare leave balances with corresponding leave history.
            $leaveBalances = $employee->employeeLeaveTypes
                ->map(function ($employeeLeaveType) use ($leaveHistory) {

                    $leaveTypeId = $employeeLeaveType->leave_type_id;

                    $usedLeaveHistory = $leaveHistory
                        ->where('leave_type_id', $leaveTypeId)
                        ->map(function ($leave) {
                            return [
                                'leave_id' => $leave->id,
                                'start_date' => $leave->start_date,
                                'end_date' => $leave->end_date,
                                'total_days' => (int) $leave->total_days,
                                'reason' => $leave->reason,
                                'status' => $leave->status,
                                'is_paid' => (bool) $leave->is_paid,
                            ];
                        })
                        ->values();

                    return [
                        'employee_leave_type_id' => $employeeLeaveType->id,
                        'leave_type_id' => $leaveTypeId,
                        'leave_name' => $employeeLeaveType->leaveType
                            ? $employeeLeaveType->leaveType->leave_name
                            : null,
                        'allocated_days' => (float) $employeeLeaveType->allocated_days,
                        'used_days' => (float) $employeeLeaveType->used_days,
                        'remaining_days' => (float) $employeeLeaveType->remaining_days,
                        'is_paid' => $employeeLeaveType->leaveType
                            ? (bool) $employeeLeaveType->leaveType->is_paid
                            : false,
                        'leave_history' => $usedLeaveHistory,
                    ];
                })
                ->values();

            return response()->json([
                'isSuccess' => true,
                'message' => 'Employee leave balance retrieved successfully.',
                'data' => [
                    'id' => $employee->id,
                    'employee_id' => $employee->employee_id,
                    'first_name' => $employee->first_name,
                    'last_name' => $employee->last_name,
                    'leave_balances' => $leaveBalances,
                    'summary' => [
                        'total_leave_types' => $leaveBalances->count(),
                        'total_allocated_days' => $leaveBalances->sum('allocated_days'),
                        'total_used_days' => $leaveBalances->sum('used_days'),
                        'total_remaining_days' => $leaveBalances->sum('remaining_days'),
                    ],
                ],
            ], 200);
        } catch (\Exception $e) {
            return response()->json([
                'isSuccess' => false,
                'message' => 'Failed to retrieve employee leave balance.',
                'error' => $e->getMessage(),
            ], 500);
        }
    }



    // ================================
    // Assign Leave Type to Employee
    // ================================

    // public function assignLeaveTypeToEmployee(Request $request)
    // {
    //     try {

    //         $validated = $request->validate([
    //             'employee_id' => 'required|integer|exists:employees,id',
    //             'leave_type_id' => 'required|integer|exists:leave_types,id',
    //             'allocated_days' => 'required|numeric|min:0',
    //         ]);

    //         // Check employee
    //         $employee = Employee::where('id', $validated['employee_id'])
    //             ->where('is_archived', 0)
    //             ->where('is_active', 1)
    //             ->first();

    //         if (!$employee) {
    //             return response()->json([
    //                 'isSuccess' => false,
    //                 'message' => 'Employee not found, inactive, or archived.',
    //             ], 404);
    //         }

    //         // Check leave type
    //         $leaveType = LeaveType::where('id', $validated['leave_type_id'])
    //             ->where('is_archived', 0)
    //             ->where('is_active', 1)
    //             ->first();

    //         if (!$leaveType) {
    //             return response()->json([
    //                 'isSuccess' => false,
    //                 'message' => 'Leave type not found, inactive, or archived.',
    //             ], 404);
    //         }

    //         // Check if already assigned
    //         $existingAssignment = EmployeeLeaveType::where(
    //             'employee_id',
    //             $validated['employee_id']
    //         )
    //             ->where(
    //                 'leave_type_id',
    //                 $validated['leave_type_id']
    //             )
    //             ->where('is_archived', 0)
    //             ->first();

    //         if ($existingAssignment) {
    //             return response()->json([
    //                 'isSuccess' => false,
    //                 'message' => 'This leave type is already assigned to this employee.',
    //             ], 409);
    //         }

    //         // Create assignment
    //         $employeeLeaveType = EmployeeLeaveType::create([
    //             'employee_id' => $validated['employee_id'],
    //             'leave_type_id' => $validated['leave_type_id'],
    //             'allocated_days' => $validated['allocated_days'],
    //             'used_days' => 0,
    //             'remaining_days' => $validated['allocated_days'],
    //             'is_active' => 1,
    //             'is_archived' => 0,
    //         ]);

    //         $employeeLeaveType->load([
    //             'employee',
    //             'leaveType'
    //         ]);

    //         return response()->json([
    //             'isSuccess' => true,
    //             'message' => 'Leave type assigned to employee successfully.',
    //             'employee_leave_type' => $employeeLeaveType,
    //         ], 201);
    //     } catch (\Exception $e) {

    //         return response()->json([
    //             'isSuccess' => false,
    //             'message' => 'Failed to assign leave type to employee.',
    //             'error' => $e->getMessage(),
    //         ], 500);
    //     }
    // }
}
