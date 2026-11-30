<?php

use App\Http\Controllers\AccountingController;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\ConfigController;
use App\Http\Controllers\CreditsController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\HrController;
use App\Http\Controllers\InventoryController;
use App\Http\Controllers\PurchaseController;
use App\Http\Controllers\SalesController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Web Routes - Restaurant Management System (RMS)
|--------------------------------------------------------------------------
*/

// Guest Authentication Routes
Route::middleware('guest')->group(function () {
    Route::get('/login', [AuthController::class, 'showLoginForm'])->name('login');
    Route::post('/login', [AuthController::class, 'login'])->name('login.attempt');
});

// Authenticated Routes
Route::middleware('auth')->group(function () {
    // Session Termination
    Route::post('/logout', [AuthController::class, 'logout'])->name('logout');
    Route::get('/logout', [AuthController::class, 'logout']); // Fallback GET redirect

    // Main Operations Dashboard
    Route::get('/', [DashboardController::class, 'index'])->name('dashboard');

    // HR Operations (Full HRIS Suite)
    Route::prefix('hr')->name('hr.')->group(function () {
        // 1. Dashboard
        Route::get('/dashboard', [\App\Http\Controllers\Hr\HrDashboardController::class, 'index'])->name('dashboard');

        // 2. People Administration
        Route::prefix('people')->name('people.')->group(function () {
            Route::get('/employees', [\App\Http\Controllers\Hr\PeopleController::class, 'employeesIndex'])->name('employees');
            Route::post('/employees', [\App\Http\Controllers\Hr\PeopleController::class, 'employeeStore'])->name('employees.store');
            Route::get('/employees/{id}', [\App\Http\Controllers\Hr\PeopleController::class, 'employeeShow'])->name('employees.show');
            Route::get('/employees/{id}/data', [\App\Http\Controllers\Hr\PeopleController::class, 'employeeData'])->name('employees.data');
            Route::put('/employees/{id}', [\App\Http\Controllers\Hr\PeopleController::class, 'employeeUpdate'])->name('employees.update');
            Route::delete('/employees/{id}', [\App\Http\Controllers\Hr\PeopleController::class, 'employeeDestroy'])->name('employees.destroy');

            // Employee Life-cycle Actions & 201 File
            Route::post('/employees/{id}/change-position', [\App\Http\Controllers\Hr\PeopleController::class, 'changePosition'])->name('employees.change-position');
            Route::post('/employees/{id}/transfer', [\App\Http\Controllers\Hr\PeopleController::class, 'transferEmployee'])->name('employees.transfer');
            Route::post('/employees/{id}/change-salary', [\App\Http\Controllers\Hr\PeopleController::class, 'changeSalary'])->name('employees.change-salary');
            Route::post('/employees/{id}/change-status', [\App\Http\Controllers\Hr\PeopleController::class, 'changeStatus'])->name('employees.change-status');
            Route::post('/employees/{id}/process-separation', [\App\Http\Controllers\Hr\PeopleController::class, 'processSeparation'])->name('employees.process-separation');
            Route::post('/employees/{id}/archive', [\App\Http\Controllers\Hr\PeopleController::class, 'archiveEmployee'])->name('employees.archive');

            // Family, Emergency Contacts & Education
            Route::post('/employees/{id}/family', [\App\Http\Controllers\Hr\PeopleController::class, 'addFamilyMember'])->name('employees.family.store');
            Route::delete('/employees/{id}/family/{index}', [\App\Http\Controllers\Hr\PeopleController::class, 'deleteFamilyMember'])->name('employees.family.destroy');
            Route::post('/employees/{id}/emergency-contacts', [\App\Http\Controllers\Hr\PeopleController::class, 'addEmergencyContact'])->name('employees.emergency.store');
            Route::delete('/employees/{id}/emergency-contacts/{contactId}', [\App\Http\Controllers\Hr\PeopleController::class, 'deleteEmergencyContact'])->name('employees.emergency.destroy');
            Route::post('/employees/{id}/education', [\App\Http\Controllers\Hr\PeopleController::class, 'addEducation'])->name('employees.education.store');
            Route::delete('/employees/{id}/education/{index}', [\App\Http\Controllers\Hr\PeopleController::class, 'deleteEducation'])->name('employees.education.destroy');

            // Documents inside Profile
            Route::post('/documents/{id}/verify', [\App\Http\Controllers\Hr\PeopleController::class, 'documentVerify'])->name('documents.verify');
            Route::post('/documents/{id}/replace', [\App\Http\Controllers\Hr\PeopleController::class, 'documentReplace'])->name('documents.replace');
            Route::get('/employees/{id}/coe', [\App\Http\Controllers\Hr\PeopleController::class, 'generateCoe'])->name('employees.coe');
            Route::get('/employees/{id}/print-201', [\App\Http\Controllers\Hr\PeopleController::class, 'print201File'])->name('employees.print-201');

            Route::get('/organization', [\App\Http\Controllers\Hr\PeopleController::class, 'organizationIndex'])->name('organization');
            Route::get('/org-structure/data', [\App\Http\Controllers\Hr\PeopleController::class, 'orgStructureData'])->name('organization.data');
            Route::post('/org-structure/assign-supervisor', [\App\Http\Controllers\Hr\PeopleController::class, 'assignSupervisor'])->name('organization.assign-supervisor');
            Route::post('/departments/{id}/assign-head', [\App\Http\Controllers\Hr\PeopleController::class, 'assignDepartmentHead'])->name('departments.assign-head');
            Route::get('/members-modal', [\App\Http\Controllers\Hr\PeopleController::class, 'getMembersModal'])->name('members-modal');

            Route::get('/departments', [\App\Http\Controllers\Hr\PeopleController::class, 'departmentsIndex'])->name('departments');
            Route::post('/departments', [\App\Http\Controllers\Hr\PeopleController::class, 'departmentStore'])->name('departments.store');
            Route::put('/departments/{id}', [\App\Http\Controllers\Hr\PeopleController::class, 'departmentUpdate'])->name('departments.update');

            Route::get('/positions', [\App\Http\Controllers\Hr\PeopleController::class, 'positionsIndex'])->name('positions');
            Route::post('/positions', [\App\Http\Controllers\Hr\PeopleController::class, 'positionStore'])->name('positions.store');
            Route::put('/positions/{id}', [\App\Http\Controllers\Hr\PeopleController::class, 'positionUpdate'])->name('positions.update');

            Route::get('/branches', [\App\Http\Controllers\Hr\PeopleController::class, 'branchesIndex'])->name('branches');
            Route::post('/branches', [\App\Http\Controllers\Hr\PeopleController::class, 'branchStore'])->name('branches.store');
            Route::put('/branches/{id}', [\App\Http\Controllers\Hr\PeopleController::class, 'branchUpdate'])->name('branches.update');

            Route::get('/companies', [\App\Http\Controllers\Hr\PeopleController::class, 'companiesIndex'])->name('companies');
            Route::post('/companies', [\App\Http\Controllers\Hr\PeopleController::class, 'companyStore'])->name('companies.store');
            Route::put('/companies/{id}', [\App\Http\Controllers\Hr\PeopleController::class, 'companyUpdate'])->name('companies.update');
            Route::delete('/companies/{id}', [\App\Http\Controllers\Hr\PeopleController::class, 'companyDestroy'])->name('companies.destroy');

            Route::get('/documents', [\App\Http\Controllers\Hr\PeopleController::class, 'documentsIndex'])->name('documents');
            Route::post('/documents', [\App\Http\Controllers\Hr\PeopleController::class, 'documentStore'])->name('documents.store');
            Route::get('/documents/{id}/download', [\App\Http\Controllers\Hr\PeopleController::class, 'documentDownload'])->name('documents.download');
            Route::delete('/documents/{id}', [\App\Http\Controllers\Hr\PeopleController::class, 'documentDestroy'])->name('documents.destroy');
        });

        // 3. Talent Acquisition & Recruitment Pipeline
        Route::prefix('recruitment')->name('recruitment.')->group(function () {
            // Vacancies
            Route::get('/vacancies', [\App\Http\Controllers\Hr\RecruitmentController::class, 'vacanciesIndex'])->name('vacancies');
            Route::post('/vacancies', [\App\Http\Controllers\Hr\RecruitmentController::class, 'vacancyStore'])->name('vacancies.store');
            Route::put('/vacancies/{id}', [\App\Http\Controllers\Hr\RecruitmentController::class, 'vacancyUpdate'])->name('vacancies.update');
            Route::post('/vacancies/{id}/publish', [\App\Http\Controllers\Hr\RecruitmentController::class, 'vacancyPublish'])->name('vacancies.publish');
            Route::post('/vacancies/{id}/unpublish', [\App\Http\Controllers\Hr\RecruitmentController::class, 'vacancyUnpublish'])->name('vacancies.unpublish');
            Route::post('/vacancies/{id}/duplicate', [\App\Http\Controllers\Hr\RecruitmentController::class, 'vacancyDuplicate'])->name('vacancies.duplicate');
            Route::post('/vacancies/{id}/close', [\App\Http\Controllers\Hr\RecruitmentController::class, 'vacancyClose'])->name('vacancies.close');

            // Applicants & Pipeline
            Route::get('/applicants', [\App\Http\Controllers\Hr\RecruitmentController::class, 'applicantsIndex'])->name('applicants');
            Route::post('/applicants', [\App\Http\Controllers\Hr\RecruitmentController::class, 'applicantStore'])->name('applicants.store');
            Route::get('/applicants/{id}/data', [\App\Http\Controllers\Hr\RecruitmentController::class, 'applicantData'])->name('applicants.data');
            Route::put('/applicants/{id}', [\App\Http\Controllers\Hr\RecruitmentController::class, 'applicantUpdate'])->name('applicants.update');
            Route::post('/applicants/{id}/stage', [\App\Http\Controllers\Hr\RecruitmentController::class, 'applicantChangeStage'])->name('applicants.stage');
            Route::post('/applicants/{id}/screening', [\App\Http\Controllers\Hr\RecruitmentController::class, 'applicantScreening'])->name('applicants.screening');
            Route::post('/applicants/{id}/final-review', [\App\Http\Controllers\Hr\RecruitmentController::class, 'applicantFinalReview'])->name('applicants.final-review');
            Route::post('/applicants/{id}/offer', [\App\Http\Controllers\Hr\RecruitmentController::class, 'applicantOffer'])->name('applicants.offer');
            Route::post('/applicants/{id}/offer-status', [\App\Http\Controllers\Hr\RecruitmentController::class, 'applicantOfferStatus'])->name('applicants.offer-status');
            Route::post('/applicants/{id}/requirements', [\App\Http\Controllers\Hr\RecruitmentController::class, 'applicantRequirementUpdate'])->name('applicants.requirements');
            Route::post('/applicants/{id}/preboarding', [\App\Http\Controllers\Hr\RecruitmentController::class, 'applicantPreboardingUpdate'])->name('applicants.preboarding');
            Route::post('/applicants/{id}/onboarding', [\App\Http\Controllers\Hr\RecruitmentController::class, 'applicantOnboardingUpdate'])->name('applicants.onboarding');
            Route::post('/applicants/{id}/convert', [\App\Http\Controllers\Hr\RecruitmentController::class, 'applicantConvertToEmployee'])->name('applicants.convert');

            // Interviews
            Route::get('/interviews', [\App\Http\Controllers\Hr\RecruitmentController::class, 'interviewsIndex'])->name('interviews');
            Route::post('/interviews', [\App\Http\Controllers\Hr\RecruitmentController::class, 'interviewStore'])->name('interviews.store');
            Route::put('/interviews/{id}', [\App\Http\Controllers\Hr\RecruitmentController::class, 'interviewUpdate'])->name('interviews.update');
            Route::post('/interviews/{id}/evaluate', [\App\Http\Controllers\Hr\RecruitmentController::class, 'interviewEvaluate'])->name('interviews.evaluate');
            Route::post('/interviews/{id}/status', [\App\Http\Controllers\Hr\RecruitmentController::class, 'interviewStatusUpdate'])->name('interviews.status');

            // Assessments
            Route::post('/assessments', [\App\Http\Controllers\Hr\RecruitmentController::class, 'assessmentStore'])->name('assessments.store');
            Route::put('/assessments/{id}', [\App\Http\Controllers\Hr\RecruitmentController::class, 'assessmentUpdate'])->name('assessments.update');
            Route::delete('/assessments/{id}', [\App\Http\Controllers\Hr\RecruitmentController::class, 'assessmentDestroy'])->name('assessments.destroy');
        });

        // 4. Attendance
        Route::prefix('attendance')->name('attendance.')->group(function () {
            Route::get('/timekeeping', [\App\Http\Controllers\Hr\AttendanceController::class, 'timekeepingIndex'])->name('timekeeping');
            Route::post('/timekeeping', [\App\Http\Controllers\Hr\AttendanceController::class, 'timekeepingStore'])->name('timekeeping.store');

            Route::get('/dtr', [\App\Http\Controllers\Hr\AttendanceController::class, 'dtrIndex'])->name('dtr');
            Route::get('/dtr/tags', [\App\Http\Controllers\Hr\AttendanceController::class, 'dtrTags'])->name('dtr.tags');
            Route::post('/dtr/export-pdf', [\App\Http\Controllers\Hr\AttendanceController::class, 'dtrExportPdf'])->name('dtr.export-pdf');

            Route::get('/schedules', [\App\Http\Controllers\Hr\AttendanceController::class, 'schedulesIndex'])->name('schedules');
            Route::post('/schedules', [\App\Http\Controllers\Hr\AttendanceController::class, 'scheduleStore'])->name('schedules.store');
            Route::post('/schedules/quick-assign', [\App\Http\Controllers\Hr\AttendanceController::class, 'scheduleQuickAssign'])->name('schedules.quick-assign');
            Route::post('/schedules/copy-week', [\App\Http\Controllers\Hr\AttendanceController::class, 'scheduleCopyWeek'])->name('schedules.copy-week');
            Route::post('/schedules/quick-fill-row', [\App\Http\Controllers\Hr\AttendanceController::class, 'scheduleQuickFillRow'])->name('schedules.quick-fill-row');
            Route::post('/schedules/batch', [\App\Http\Controllers\Hr\AttendanceController::class, 'scheduleBatchStore'])->name('schedules.batch');
            Route::post('/schedules/update-employee-department', [\App\Http\Controllers\Hr\AttendanceController::class, 'updateEmployeeDepartment'])->name('schedules.update-employee-department');
            Route::post('/shifts', [\App\Http\Controllers\Hr\AttendanceController::class, 'shiftTemplateStore'])->name('shifts.store');
            Route::put('/shifts/{id}', [\App\Http\Controllers\Hr\AttendanceController::class, 'shiftTemplateUpdate'])->name('shifts.update');
            Route::delete('/shifts/{id}', [\App\Http\Controllers\Hr\AttendanceController::class, 'shiftTemplateDestroy'])->name('shifts.destroy');

            Route::post('/schedules/assign-default-shift', [\App\Http\Controllers\Hr\AttendanceController::class, 'assignDefaultShift'])->name('schedules.assign-default-shift');

            Route::get('/overtime', [\App\Http\Controllers\Hr\AttendanceController::class, 'overtimeIndex'])->name('overtime');
            Route::post('/overtime/{id}/approve', [\App\Http\Controllers\Hr\AttendanceController::class, 'overtimeApprove'])->name('overtime.approve');
            Route::post('/overtime/{id}/reject', [\App\Http\Controllers\Hr\AttendanceController::class, 'overtimeReject'])->name('overtime.reject');
            Route::post('/overtime/batch-approve', [\App\Http\Controllers\Hr\AttendanceController::class, 'overtimeBatchApprove'])->name('overtime.batch-approve');

            Route::get('/undertime', [\App\Http\Controllers\Hr\AttendanceController::class, 'undertimeIndex'])->name('undertime');
            Route::post('/undertime/{id}/authorize', [\App\Http\Controllers\Hr\AttendanceController::class, 'undertimeAuthorize'])->name('undertime.authorize');
            Route::post('/undertime/{id}/reject', [\App\Http\Controllers\Hr\AttendanceController::class, 'undertimeReject'])->name('undertime.reject');
            Route::post('/undertime/batch-authorize', [\App\Http\Controllers\Hr\AttendanceController::class, 'undertimeBatchAuthorize'])->name('undertime.batch-authorize');

            Route::get('/corrections', [\App\Http\Controllers\Hr\AttendanceController::class, 'correctionsIndex'])->name('corrections');
            Route::post('/corrections', [\App\Http\Controllers\Hr\AttendanceController::class, 'correctionStore'])->name('corrections.store');
            Route::post('/corrections/{id}/review', [\App\Http\Controllers\Hr\AttendanceController::class, 'correctionReview'])->name('corrections.review');
            Route::delete('/corrections/{id}', [\App\Http\Controllers\Hr\AttendanceController::class, 'manualEntryDestroy'])->name('corrections.destroy');
            Route::get('/corrections/lookup', [\App\Http\Controllers\Hr\AttendanceController::class, 'lookupAttendance'])->name('corrections.lookup');

            // Semantic Aliases for Manual Time Entries
            Route::get('/manual-entries', [\App\Http\Controllers\Hr\AttendanceController::class, 'correctionsIndex'])->name('manual-entries');
            Route::post('/manual-entries', [\App\Http\Controllers\Hr\AttendanceController::class, 'correctionStore'])->name('manual-entries.store');
            Route::get('/manual-entries/lookup', [\App\Http\Controllers\Hr\AttendanceController::class, 'lookupAttendance'])->name('manual-entries.lookup');
            Route::delete('/manual-entries/{id}', [\App\Http\Controllers\Hr\AttendanceController::class, 'manualEntryDestroy'])->name('manual-entries.destroy');
        });

        // 5. Leave & Absence
        Route::prefix('leave')->name('leave.')->group(function () {
            Route::get('/requests', [\App\Http\Controllers\Hr\LeaveController::class, 'requestsIndex'])->name('requests');
            Route::post('/requests', [\App\Http\Controllers\Hr\LeaveController::class, 'requestStore'])->name('requests.store');
            Route::post('/requests/{id}/review', [\App\Http\Controllers\Hr\LeaveController::class, 'requestReview'])->name('requests.review');

            Route::get('/types', [\App\Http\Controllers\Hr\LeaveController::class, 'typesIndex'])->name('types');
            Route::post('/types', [\App\Http\Controllers\Hr\LeaveController::class, 'typeStore'])->name('types.store');
            Route::put('/types/{id}', [\App\Http\Controllers\Hr\LeaveController::class, 'typeUpdate'])->name('types.update');

            Route::get('/credits', [\App\Http\Controllers\Hr\LeaveController::class, 'creditsIndex'])->name('credits');
            Route::post('/credits/adjust', [\App\Http\Controllers\Hr\LeaveController::class, 'creditsAdjust'])->name('credits.adjust');

            Route::get('/reports', [\App\Http\Controllers\Hr\LeaveController::class, 'reportsIndex'])->name('reports');
        });

        // 6. Payroll
        Route::prefix('payroll')->name('payroll.')->group(function () {
            Route::get('/periods', [\App\Http\Controllers\Hr\PayrollController::class, 'periodsIndex'])->name('periods');
            Route::post('/periods', [\App\Http\Controllers\Hr\PayrollController::class, 'periodStore'])->name('periods.store');
            Route::post('/periods/{id}/status', [\App\Http\Controllers\Hr\PayrollController::class, 'periodStatusUpdate'])->name('periods.status');

            Route::get('/process', [\App\Http\Controllers\Hr\PayrollController::class, 'processIndex'])->name('process');
            Route::post('/process/run', [\App\Http\Controllers\Hr\PayrollController::class, 'processRun'])->name('process.run');

            Route::get('/register', [\App\Http\Controllers\Hr\PayrollController::class, 'registerIndex'])->name('register');

            Route::get('/payslips', [\App\Http\Controllers\Hr\PayrollController::class, 'payslipsIndex'])->name('payslips');
            Route::get('/payslips/{id}', [\App\Http\Controllers\Hr\PayrollController::class, 'payslipShow'])->name('payslips.show');

            Route::post('/adjustments', [\App\Http\Controllers\Hr\PayrollController::class, 'adjustmentStore'])->name('adjustments.store');

            Route::get('/statutory-rules', [\App\Http\Controllers\Hr\PayrollController::class, 'statutoryRulesIndex'])->name('statutory-rules');
            Route::put('/statutory-rules/{id}', [\App\Http\Controllers\Hr\PayrollController::class, 'statutoryRuleUpdate'])->name('statutory-rules.update');

            // Wage Distortion Converter
            Route::get('/wage-distortion', [\App\Http\Controllers\Hr\PayrollController::class, 'wageDistortionIndex'])->name('wage-distortion');
            Route::post('/wage-distortion/calculate', [\App\Http\Controllers\Hr\PayrollController::class, 'wageDistortionCalculate'])->name('wage-distortion.calculate');
            Route::post('/wage-distortion/apply', [\App\Http\Controllers\Hr\PayrollController::class, 'wageDistortionApply'])->name('wage-distortion.apply');
            Route::post('/wage-distortion/export', [\App\Http\Controllers\Hr\PayrollController::class, 'wageDistortionExport'])->name('wage-distortion.export');
            Route::get('/wage-distortion/export', [\App\Http\Controllers\Hr\PayrollController::class, 'wageDistortionExport'])->name('wage-distortion.export.get');

            // Holidays Management
            Route::get('/holidays', [\App\Http\Controllers\Hr\PayrollController::class, 'holidaysIndex'])->name('holidays');
            Route::post('/holidays', [\App\Http\Controllers\Hr\PayrollController::class, 'holidayStore'])->name('holidays.store');
            Route::put('/holidays/{id}', [\App\Http\Controllers\Hr\PayrollController::class, 'holidayUpdate'])->name('holidays.update');
            Route::delete('/holidays/{id}', [\App\Http\Controllers\Hr\PayrollController::class, 'holidayDestroy'])->name('holidays.destroy');
            Route::post('/holidays/import', [\App\Http\Controllers\Hr\PayrollController::class, 'holidayImport'])->name('holidays.import');
            Route::get('/holidays/export', [\App\Http\Controllers\Hr\PayrollController::class, 'holidayExport'])->name('holidays.export');
            Route::post('/holidays/settings', [\App\Http\Controllers\Hr\PayrollController::class, 'holidaySettingsUpdate'])->name('holidays.settings');

            // Premium Pay Management
            Route::get('/premium-pay', [\App\Http\Controllers\Hr\PayrollController::class, 'premiumPayIndex'])->name('premium-pay');
            Route::post('/premium-pay/{id}/approve', [\App\Http\Controllers\Hr\PayrollController::class, 'premiumPayApprove'])->name('premium-pay.approve');
            Route::post('/premium-pay/{id}/reject', [\App\Http\Controllers\Hr\PayrollController::class, 'premiumPayReject'])->name('premium-pay.reject');
            Route::post('/premium-pay/bulk-approve', [\App\Http\Controllers\Hr\PayrollController::class, 'premiumPayBulkApprove'])->name('premium-pay.bulk-approve');
            Route::post('/premium-pay/bulk-reject', [\App\Http\Controllers\Hr\PayrollController::class, 'premiumPayBulkReject'])->name('premium-pay.bulk-reject');
            Route::post('/premium-pay/recalculate', [\App\Http\Controllers\Hr\PayrollController::class, 'premiumPayRecalculate'])->name('premium-pay.recalculate');
            Route::post('/premium-pay/settings', [\App\Http\Controllers\Hr\PayrollController::class, 'premiumPaySettingsUpdate'])->name('premium-pay.settings');

            Route::get('/reports', [\App\Http\Controllers\Hr\PayrollController::class, 'registerIndex'])->name('reports');
        });

        // 7. Performance
        Route::prefix('performance')->name('performance.')->group(function () {
            Route::get('/periods', [\App\Http\Controllers\Hr\PerformanceController::class, 'periodsIndex'])->name('periods');
            Route::post('/periods', [\App\Http\Controllers\Hr\PerformanceController::class, 'periodStore'])->name('periods.store');

            Route::get('/criteria', [\App\Http\Controllers\Hr\PerformanceController::class, 'criteriaIndex'])->name('criteria');
            Route::post('/criteria', [\App\Http\Controllers\Hr\PerformanceController::class, 'criterionStore'])->name('criteria.store');

            Route::get('/evaluations', [\App\Http\Controllers\Hr\PerformanceController::class, 'evaluationsIndex'])->name('evaluations');
            Route::get('/evaluations/{id}/evaluate', [\App\Http\Controllers\Hr\PerformanceController::class, 'evaluationCreate'])->name('evaluations.form');
            Route::post('/evaluations', [\App\Http\Controllers\Hr\PerformanceController::class, 'evaluationStore'])->name('evaluations.store');

            Route::get('/reports', [\App\Http\Controllers\Hr\PerformanceController::class, 'reportsIndex'])->name('reports');
        });

        // 8. Training
        Route::prefix('training')->name('training.')->group(function () {
            Route::get('/programs', [\App\Http\Controllers\Hr\TrainingController::class, 'programsIndex'])->name('programs');
            Route::post('/programs', [\App\Http\Controllers\Hr\TrainingController::class, 'programStore'])->name('programs.store');
            Route::put('/programs/{id}', [\App\Http\Controllers\Hr\TrainingController::class, 'programUpdate'])->name('programs.update');

            Route::get('/records', [\App\Http\Controllers\Hr\TrainingController::class, 'recordsIndex'])->name('records');
            Route::post('/records', [\App\Http\Controllers\Hr\TrainingController::class, 'enrollmentStore'])->name('records.store');
            Route::post('/enrollments', [\App\Http\Controllers\Hr\TrainingController::class, 'enrollmentStore'])->name('enrollments.store');

            Route::get('/reports', [\App\Http\Controllers\Hr\TrainingController::class, 'reportsIndex'])->name('reports');
        });

        // 9. Reports
        Route::prefix('reports')->name('reports.')->group(function () {
            Route::get('/', [\App\Http\Controllers\Hr\HrReportController::class, 'index'])->name('index');
            Route::get('/export/employees', [\App\Http\Controllers\Hr\HrReportController::class, 'exportEmployees'])->name('export.employees');
            Route::get('/export/employees/excel', [\App\Http\Controllers\Hr\HrReportController::class, 'exportEmployeesExcel'])->name('export.employees.excel');
            Route::get('/export/attendance', [\App\Http\Controllers\Hr\HrReportController::class, 'exportAttendance'])->name('export.attendance');
            Route::get('/export/attendance/excel', [\App\Http\Controllers\Hr\HrReportController::class, 'exportAttendanceExcel'])->name('export.attendance.excel');
            Route::get('/export/payroll', [\App\Http\Controllers\Hr\HrReportController::class, 'exportPayroll'])->name('export.payroll');
            Route::get('/export/payroll/excel', [\App\Http\Controllers\Hr\HrReportController::class, 'exportPayrollExcel'])->name('export.payroll.excel');

            // Audit & History Reports
            Route::get('/change-of-schedule', [\App\Http\Controllers\Hr\HrReportController::class, 'changeOfScheduleReport'])->name('change-of-schedule');
            Route::get('/export/change-of-schedule', [\App\Http\Controllers\Hr\HrReportController::class, 'exportChangeOfSchedule'])->name('export.change-of-schedule');

            Route::get('/overtime-history', [\App\Http\Controllers\Hr\HrReportController::class, 'overtimeHistoryReport'])->name('overtime-history');
            Route::get('/export/overtime-history', [\App\Http\Controllers\Hr\HrReportController::class, 'exportOvertimeHistory'])->name('export.overtime-history');

            Route::get('/manual-entries-history', [\App\Http\Controllers\Hr\HrReportController::class, 'manualEntriesHistoryReport'])->name('manual-entries-history');
            Route::get('/export/manual-entries-history', [\App\Http\Controllers\Hr\HrReportController::class, 'exportManualEntriesHistory'])->name('export.manual-entries-history');

            // Attendance Compliance Reports
            Route::get('/authorized-undertime', [\App\Http\Controllers\Hr\HrReportController::class, 'authorizedUndertimeReport'])->name('authorized-undertime');
            Route::get('/export/authorized-undertime', [\App\Http\Controllers\Hr\HrReportController::class, 'exportAuthorizedUndertime'])->name('export.authorized-undertime');

            Route::get('/unauthorized-undertime', [\App\Http\Controllers\Hr\HrReportController::class, 'unauthorizedUndertimeReport'])->name('unauthorized-undertime');
            Route::get('/export/unauthorized-undertime', [\App\Http\Controllers\Hr\HrReportController::class, 'exportUnauthorizedUndertime'])->name('export.unauthorized-undertime');

            Route::get('/unauthorized-absences', [\App\Http\Controllers\Hr\HrReportController::class, 'unauthorizedAbsencesReport'])->name('unauthorized-absences');
            Route::get('/export/unauthorized-absences', [\App\Http\Controllers\Hr\HrReportController::class, 'exportUnauthorizedAbsences'])->name('export.unauthorized-absences');

            Route::get('/authorized-leave-of-absence', [\App\Http\Controllers\Hr\HrReportController::class, 'authorizedLeaveOfAbsenceReport'])->name('authorized-leave-of-absence');
            Route::get('/export/authorized-leave-of-absence', [\App\Http\Controllers\Hr\HrReportController::class, 'exportAuthorizedLeaveOfAbsence'])->name('export.authorized-leave-of-absence');

            Route::get('/tardiness', [\App\Http\Controllers\Hr\HrReportController::class, 'tardinessReport'])->name('tardiness');
            Route::get('/export/tardiness', [\App\Http\Controllers\Hr\HrReportController::class, 'exportTardiness'])->name('export.tardiness');

            Route::get('/attendance-summary', [\App\Http\Controllers\Hr\HrReportController::class, 'attendanceSummaryReport'])->name('attendance-summary');
            Route::get('/export/attendance-summary', [\App\Http\Controllers\Hr\HrReportController::class, 'exportAttendanceSummary'])->name('export.attendance-summary');

            Route::get('/individual-attendance-summary', [\App\Http\Controllers\Hr\HrReportController::class, 'individualAttendanceSummaryReport'])->name('individual-attendance-summary');
            Route::get('/export/individual-attendance-summary', [\App\Http\Controllers\Hr\HrReportController::class, 'exportIndividualAttendanceSummary'])->name('export.individual-attendance-summary');

            Route::get('/employee-attendance-profile', [\App\Http\Controllers\Hr\HrReportController::class, 'employeeAttendanceProfileReport'])->name('employee-attendance-profile');
            Route::get('/export/employee-attendance-profile', [\App\Http\Controllers\Hr\HrReportController::class, 'exportEmployeeAttendanceProfile'])->name('export.employee-attendance-profile');
        });

        // 10. Administration
        Route::prefix('admin')->name('admin.')->group(function () {
            Route::get('/users', [\App\Http\Controllers\Hr\HrAdminController::class, 'usersIndex'])->name('users');
            Route::post('/users', [\App\Http\Controllers\Hr\HrAdminController::class, 'userStore'])->name('users.store');
            Route::put('/users/{id}', [\App\Http\Controllers\Hr\HrAdminController::class, 'userUpdate'])->name('users.update');
            Route::post('/users/{id}/reset-password', [\App\Http\Controllers\Hr\HrAdminController::class, 'userPasswordReset'])->name('users.reset-password');

            Route::get('/roles', [\App\Http\Controllers\Hr\HrAdminController::class, 'rolesIndex'])->name('roles');
            Route::post('/roles', [\App\Http\Controllers\Hr\HrAdminController::class, 'roleStore'])->name('roles.store');
            Route::delete('/roles/{id}', [\App\Http\Controllers\Hr\HrAdminController::class, 'roleDestroy'])->name('roles.destroy');
            Route::post('/roles/{id}/permissions', [\App\Http\Controllers\Hr\HrAdminController::class, 'roleUpdatePermissions'])->name('roles.permissions');
            Route::post('/roles/employees/{id}/permissions', [\App\Http\Controllers\Hr\HrAdminController::class, 'employeeUpdatePermissions'])->name('roles.employee-permissions');

            Route::get('/settings', [\App\Http\Controllers\Hr\HrAdminController::class, 'settingsIndex'])->name('settings');
            Route::post('/settings', [\App\Http\Controllers\Hr\HrAdminController::class, 'settingsUpdate'])->name('settings.update');

            Route::get('/audit-logs', [\App\Http\Controllers\Hr\HrAdminController::class, 'auditLogsIndex'])->name('audit-logs');
            Route::get('/audit_logs', [\App\Http\Controllers\Hr\HrAdminController::class, 'auditLogsIndex'])->name('audit_logs');
            Route::get('/notifications/{id}/read', [\App\Http\Controllers\Hr\HrAdminController::class, 'markNotificationRead'])->name('notifications.read');
        });

        // Legacy compatibility routes mapped to modern HR controllers
        Route::get('/employee', [\App\Http\Controllers\Hr\PeopleController::class, 'employeesIndex'])->name('employee');
        Route::get('/users-auth', [\App\Http\Controllers\Hr\HrAdminController::class, 'usersIndex'])->name('users-auth');
        Route::get('/attendance-schedule', [\App\Http\Controllers\Hr\AttendanceController::class, 'schedulesIndex'])->name('attendance-schedule');
        Route::get('/attendance-checkin', [\App\Http\Controllers\Hr\AttendanceController::class, 'timekeepingIndex'])->name('attendance-checkin');
        Route::get('/employee-leave', [\App\Http\Controllers\Hr\LeaveController::class, 'requestsIndex'])->name('employee-leave');
    });

    // Sales Operations
    Route::prefix('sales')->name('sales.')->group(function () {
        Route::get('/dashboard', [SalesController::class, 'dashboard'])->name('dashboard');
        Route::get('/quotes', [SalesController::class, 'quotes'])->name('quotes');
        Route::get('/orders', [SalesController::class, 'orders'])->name('orders');
        Route::get('/deliveries', [SalesController::class, 'deliveries'])->name('deliveries');
        Route::get('/bills', [SalesController::class, 'bills'])->name('bills');
        Route::get('/daily-sales', [SalesController::class, 'dailySales'])->name('daily-sales');
        Route::get('/payment-report', [SalesController::class, 'paymentReport'])->name('payment-report');
        Route::get('/reconciliations', [SalesController::class, 'reconciliations'])->name('reconciliations');
        Route::get('/discount-config', [SalesController::class, 'discountConfig'])->name('discount-config');
        Route::get('/voucher-config', [SalesController::class, 'voucherConfig'])->name('voucher-config');
        Route::get('/bundle-promotions', [SalesController::class, 'bundlePromotions'])->name('bundle-promotions');
        Route::get('/customer-masterlist', [SalesController::class, 'customerMasterlist'])->name('customer-masterlist');

        // Customer Masterlist & 360° MDM APIs (Single Source of Truth: acct_customers)
        Route::get('/api/customers', [SalesController::class, 'apiGetCustomers'])->name('api.customers.index');
        Route::post('/api/customers/save', [SalesController::class, 'apiSaveCustomer'])->name('api.customers.save');
        Route::post('/api/customers/check-duplicates', [SalesController::class, 'apiCheckCustomerDuplicates'])->name('api.customers.check-duplicates');
        Route::get('/api/customers/{customerId}/profile', [SalesController::class, 'apiGetCustomerProfile'])->name('api.customers.profile');
        Route::post('/api/customers/{customerId}/convert', [SalesController::class, 'apiConvertCustomerProspect'])->name('api.customers.convert');
        Route::post('/api/customers/{customerId}/archive', [SalesController::class, 'apiToggleCustomerArchive'])->name('api.customers.archive');
        Route::post('/api/customers/{customerId}/toggle-hold', [SalesController::class, 'apiToggleCustomerHold'])->name('api.customers.toggle-hold');
        Route::get('/api/customers/{customerId}/credit-check', [SalesController::class, 'apiCheckCustomerCredit'])->name('api.customers.credit-check');
        Route::post('/api/customers/{customerId}/contacts/save', [SalesController::class, 'apiSaveCustomerContact'])->name('api.customers.contacts.save');
        Route::delete('/api/customers/{customerId}/contacts/{contactId}', [SalesController::class, 'apiDeleteCustomerContact'])->name('api.customers.contacts.delete');
        Route::post('/api/customers/{customerId}/addresses/save', [SalesController::class, 'apiSaveCustomerAddress'])->name('api.customers.addresses.save');
        Route::delete('/api/customers/{customerId}/addresses/{addressId}', [SalesController::class, 'apiDeleteCustomerAddress'])->name('api.customers.addresses.delete');
        Route::post('/api/customers/{customerId}/price-list/save', [SalesController::class, 'apiSaveCustomerPriceList'])->name('api.customers.price-list.save');
        Route::delete('/api/customers/{customerId}/price-list/{priceListId}', [SalesController::class, 'apiDeleteCustomerPriceList'])->name('api.customers.price-list.delete');
        Route::post('/api/customers/{customerId}/documents/save', [SalesController::class, 'apiSaveCustomerDocument'])->name('api.customers.documents.save');
        Route::delete('/api/customers/{customerId}/documents/{documentId}', [SalesController::class, 'apiDeleteCustomerDocument'])->name('api.customers.documents.delete');
        Route::post('/api/customers/{customerId}/activities/save', [SalesController::class, 'apiSaveCustomerActivity'])->name('api.customers.activities.save');

        // Sales Quotes APIs
        Route::get('/api/quotes', [SalesController::class, 'apiGetQuotes'])->name('api.quotes.index');
        Route::post('/api/quotes/save-draft', [SalesController::class, 'apiSaveQuoteDraft'])->name('api.quotes.save-draft');
        Route::post('/api/quotes/transition-status', [SalesController::class, 'apiTransitionQuoteStatus'])->name('api.quotes.transition-status');
        Route::post('/api/quotes/revise', [SalesController::class, 'apiReviseQuote'])->name('api.quotes.revise');
        Route::post('/api/quotes/convert-order', [SalesController::class, 'apiConvertQuoteToOrder'])->name('api.quotes.convert-order');
        Route::post('/api/quotes/batch-archive', [SalesController::class, 'apiBatchArchiveQuotes'])->name('api.quotes.batch-archive');
        Route::post('/api/quotes/batch-delete', [SalesController::class, 'apiBatchDeleteQuotes'])->name('api.quotes.batch-delete');

        // Sales Orders & Fulfillment APIs
        Route::get('/api/orders', [SalesController::class, 'apiGetOrders'])->name('api.orders.index');
        Route::post('/api/orders/save-draft', [SalesController::class, 'apiSaveOrderDraft'])->name('api.orders.save-draft');
        Route::post('/api/orders/confirm', [SalesController::class, 'apiConfirmOrder'])->name('api.orders.confirm');
        Route::post('/api/orders/{salesOrderId}/credit-review', [SalesController::class, 'apiResolveCreditReview'])->name('api.orders.credit-review');
        Route::post('/api/orders/{salesOrderId}/create-delivery', [SalesController::class, 'apiCreateDelivery'])->name('api.orders.create-delivery');
        Route::post('/api/orders/{salesOrderId}/create-bill', [SalesController::class, 'apiCreateOrPostBill'])->name('api.orders.create-bill');
        Route::post('/api/orders/{salesOrderId}/cancel', [SalesController::class, 'apiCancelOrder'])->name('api.orders.cancel');
        Route::post('/api/orders/{salesOrderId}/quote-stage', [SalesController::class, 'apiUnifiedQuoteStage'])->name('api.orders.quote-stage');
        Route::post('/api/orders/{salesOrderId}/revise-quote', [SalesController::class, 'apiUnifiedQuoteRevise'])->name('api.orders.revise-quote');
        Route::post('/api/orders/batch-archive', [SalesController::class, 'apiBatchArchiveOrders'])->name('api.orders.batch-archive');

        // Promotions APIs (Discounts, Vouchers, Bundles)
        Route::post('/api/discounts/save', [SalesController::class, 'apiSaveDiscount'])->name('api.discounts.save');
        Route::post('/api/discounts/{discountId}/toggle', [SalesController::class, 'apiToggleDiscount'])->name('api.discounts.toggle');
        Route::post('/api/vouchers/save', [SalesController::class, 'apiSaveVoucher'])->name('api.vouchers.save');
        Route::post('/api/vouchers/{voucherId}/toggle', [SalesController::class, 'apiToggleVoucher'])->name('api.vouchers.toggle');
        Route::post('/api/vouchers/validate', [SalesController::class, 'apiValidateVoucher'])->name('api.vouchers.validate');
        Route::post('/api/bundles/save', [SalesController::class, 'apiSaveBundle'])->name('api.bundles.save');
        Route::post('/api/bundles/{bundleId}/toggle', [SalesController::class, 'apiToggleBundle'])->name('api.bundles.toggle');
        Route::post('/api/bundles/{bundleId}/explode', [SalesController::class, 'apiExplodeBundle'])->name('api.bundles.explode');
        Route::get('/api/promotions/{module}/telemetry', [SalesController::class, 'apiGetPromotionTelemetry'])->name('api.promotions.telemetry');

        // Reports & 3-Way Reconciliation APIs
        Route::get('/api/reports/daily-sales', [SalesController::class, 'apiGetDailySalesReport'])->name('api.reports.daily-sales');
        Route::get('/api/reports/payments', [SalesController::class, 'apiGetPaymentReport'])->name('api.reports.payments');
        Route::get('/api/reconciliations', [SalesController::class, 'apiGetReconciliations'])->name('api.reconciliations.index');
        Route::post('/api/reconciliations/{salesOrderId}/resync', [SalesController::class, 'apiResyncOrderState'])->name('api.reconciliations.resync');
    });

    // Inventory Operations
    Route::prefix('inventory')->name('inventory.')->group(function () {
        Route::get('/dashboard', [InventoryController::class, 'dashboard'])->name('dashboard');
        Route::get('/stocks-overview', [InventoryController::class, 'stocksOverview'])->name('stocks-overview');
        Route::get('/beg-balance', [InventoryController::class, 'begBalance'])->name('beg-balance');
        Route::get('/api/opening-stock', [InventoryController::class, 'apiGetOpeningStockBatches'])->name('api.opening-stock.index');
        Route::post('/api/opening-stock/save-draft', [InventoryController::class, 'apiSaveOpeningStockDraft'])->name('api.opening-stock.save-draft');
        Route::post('/api/opening-stock/{id}/post', [InventoryController::class, 'apiPostOpeningStockBatch'])->name('api.opening-stock.post');
        Route::post('/api/opening-stock/{id}/cancel', [InventoryController::class, 'apiCancelOpeningStockDraft'])->name('api.opening-stock.cancel');
        Route::post('/api/opening-stock/{id}/reverse', [InventoryController::class, 'apiReverseOpeningStockBatch'])->name('api.opening-stock.reverse');
        Route::get('/api/migration/template/{entity}', [InventoryController::class, 'apiDownloadMigrationTemplate'])->name('api.migration.template');
        Route::post('/api/migration/preview', [InventoryController::class, 'apiPreviewMasterDataImport'])->name('api.migration.preview');
        Route::post('/api/migration/commit', [InventoryController::class, 'apiCommitMasterDataImport'])->name('api.migration.commit');
        Route::get('/api/migration/logs', [InventoryController::class, 'apiGetMigrationLogs'])->name('api.migration.logs');
        Route::get('/stock-in', [InventoryController::class, 'stockIn'])->name('stock-in');
        Route::get('/stock-out', [InventoryController::class, 'stockOut'])->name('stock-out');
        Route::get('/internal-transfer', [InventoryController::class, 'internalTransfer'])->name('internal-transfer');
        Route::get('/production', [InventoryController::class, 'production'])->name('production');
        Route::get('/stock-adjustment', [InventoryController::class, 'stockAdjustment'])->name('stock-adjustment');
        Route::get('/api/stock-adjustments', [InventoryController::class, 'apiGetStockAdjustments'])->name('api.stock-adjustments.index');
        Route::post('/api/stock-adjustments/save-draft', [InventoryController::class, 'apiSaveStockAdjustmentDraft'])->name('api.stock-adjustments.save-draft');
        Route::post('/api/stock-adjustments/{id}/submit', [InventoryController::class, 'apiSubmitStockAdjustment'])->name('api.stock-adjustments.submit');
        Route::post('/api/stock-adjustments/{id}/approve', [InventoryController::class, 'apiApproveStockAdjustment'])->name('api.stock-adjustments.approve');
        Route::post('/api/stock-adjustments/{id}/reject', [InventoryController::class, 'apiRejectStockAdjustment'])->name('api.stock-adjustments.reject');
        Route::post('/api/stock-adjustments/{id}/post', [InventoryController::class, 'apiPostStockAdjustment'])->name('api.stock-adjustments.post');
        Route::post('/api/stock-adjustments/{id}/reverse', [InventoryController::class, 'apiReverseStockAdjustment'])->name('api.stock-adjustments.reverse');
        Route::post('/api/stock-adjustments/reasons/save', [InventoryController::class, 'apiSaveAdjustmentReason'])->name('api.stock-adjustments.reasons.save');
        Route::get('/api/cycle-counts', [InventoryController::class, 'apiGetCycleCounts'])->name('api.cycle-counts.index');
        Route::post('/api/cycle-counts/abc-recompute', [InventoryController::class, 'apiRecomputeAbcClassification'])->name('api.cycle-counts.abc-recompute');
        Route::post('/api/cycle-counts/create', [InventoryController::class, 'apiCreateCycleCount'])->name('api.cycle-counts.create');
        Route::post('/api/cycle-counts/{id}/start', [InventoryController::class, 'apiStartCycleCount'])->name('api.cycle-counts.start');
        Route::post('/api/cycle-counts/{id}/record-counts', [InventoryController::class, 'apiRecordCycleCountLines'])->name('api.cycle-counts.record');
        Route::post('/api/cycle-counts/{id}/submit', [InventoryController::class, 'apiSubmitCycleCount'])->name('api.cycle-counts.submit');
        Route::post('/api/cycle-counts/{id}/approve-post', [InventoryController::class, 'apiApprovePostCycleCount'])->name('api.cycle-counts.approve-post');
        Route::post('/api/cycle-counts/{id}/cancel', [InventoryController::class, 'apiCancelCycleCount'])->name('api.cycle-counts.cancel');
        Route::get('/waste-expiry', [InventoryController::class, 'wasteExpiry'])->name('waste-expiry');
        Route::get('/product-categories', [InventoryController::class, 'productCategories'])->name('product-categories');
        Route::get('/api/items', [InventoryController::class, 'apiGetItems'])->name('api.items.index');
        Route::get('/api/items/barcode-lookup', [InventoryController::class, 'apiLookupItemByBarcode'])->name('api.items.barcode-lookup');
        Route::post('/api/items/save', [InventoryController::class, 'apiSaveItem'])->name('api.items.save');
        Route::post('/api/items/import', [InventoryController::class, 'apiImportItems'])->name('api.items.import');
        Route::post('/api/items/{id}/lifecycle', [InventoryController::class, 'apiTransitionItemLifecycle'])->name('api.items.lifecycle');
        Route::get('/api/items/{id}/atp', [InventoryController::class, 'apiGetItemAtp'])->name('api.items.atp');
        Route::delete('/api/items/{id}', [InventoryController::class, 'apiDeleteItem'])->name('api.items.delete');
        Route::post('/api/categories/save', [InventoryController::class, 'apiSaveCategory'])->name('api.categories.save');
        Route::delete('/api/categories', [InventoryController::class, 'apiDeleteCategory'])->name('api.categories.delete');
        Route::get('/recipe-management', [InventoryController::class, 'recipeManagement'])->name('recipe-management');
        Route::get('/api/boms', [InventoryController::class, 'apiGetBoms'])->name('api.boms.index');
        Route::post('/api/boms', [InventoryController::class, 'apiSaveBom'])->name('api.boms.save');
        Route::delete('/api/boms/{id}', [InventoryController::class, 'apiDeleteBom'])->name('api.boms.delete');
        Route::get('/reorder-rules', [InventoryController::class, 'reorderingRules'])->name('reorder-rules');
        Route::get('/api/reorder-rules', [InventoryController::class, 'apiGetReorderRulesData'])->name('api.reorder-rules');
        Route::post('/api/reorder-rules/save', [InventoryController::class, 'apiSaveReorderRule'])->name('api.reorder-rules.save');
        Route::post('/api/reorder-rules/{id}/toggle', [InventoryController::class, 'apiToggleReorderRule'])->name('api.reorder-rules.toggle');
        Route::delete('/api/reorder-rules/{id}', [InventoryController::class, 'apiDeleteReorderRule'])->name('api.reorder-rules.delete');
        Route::post('/api/reorder-rules/simulate', [InventoryController::class, 'apiRunReplenishmentSimulation'])->name('api.reorder-rules.simulate');
        Route::post('/api/reorder-rules/generate-drafts', [InventoryController::class, 'apiBatchGenerateDrafts'])->name('api.reorder-rules.generate-drafts');
        Route::get('/api/vendor-price-lists', [InventoryController::class, 'apiGetVendorPriceLists'])->name('api.vpl.index');
        Route::post('/api/vendor-price-lists/save', [InventoryController::class, 'apiSaveVendorPriceList'])->name('api.vpl.save');
        Route::delete('/api/vendor-price-lists/{id}', [InventoryController::class, 'apiDeleteVendorPriceList'])->name('api.vpl.delete');
        Route::post('/api/mrp/forecast-run', [InventoryController::class, 'apiRunDemandForecastMrp'])->name('api.mrp.forecast-run');
        Route::get('/api/mrp/forecast-runs', [InventoryController::class, 'apiGetForecastRuns'])->name('api.mrp.runs.index');
        Route::post('/api/mrp/convert-to-po', [InventoryController::class, 'apiConvertMrpToPo'])->name('api.mrp.convert-po');
        Route::post('/api/mrp/apply-safety-stock', [InventoryController::class, 'apiApplyForecastSafetyStock'])->name('api.mrp.apply-safety-stock');

        // Configuration Submodules: Warehouse & Storage Area, Movement Type & Supply Flows, and UOM
        Route::get('/configuration/warehouses', [InventoryController::class, 'warehouseStorageAreas'])->name('warehouses');
        Route::get('/configuration/movement-flows', [InventoryController::class, 'movementSupplyFlows'])->name('movement-flows');
        Route::get('/configuration/uom', [InventoryController::class, 'uomConfiguration'])->name('uom');
        Route::get('/mobile-wms', [InventoryController::class, 'mobileWms'])->name('mobile-wms');
        Route::get('/api/governance/scopes', [InventoryController::class, 'apiGetAclScopes'])->name('api.governance.scopes.index');
        Route::post('/api/governance/scopes/save', [InventoryController::class, 'apiSaveAclScope'])->name('api.governance.scopes.save');
        Route::delete('/api/governance/scopes/{id}', [InventoryController::class, 'apiDeleteAclScope'])->name('api.governance.scopes.delete');
        Route::get('/api/zpl/templates', [InventoryController::class, 'apiGetZplTemplates'])->name('api.zpl.templates.index');
        Route::post('/api/zpl/templates/save', [InventoryController::class, 'apiSaveZplTemplate'])->name('api.zpl.templates.save');
        Route::post('/api/zpl/render', [InventoryController::class, 'apiRenderZplLabel'])->name('api.zpl.render');
        Route::get('/api/mobile-wms/scan', [InventoryController::class, 'apiMobileWmsScan'])->name('api.mobile-wms.scan');
        Route::post('/api/mobile-wms/execute', [InventoryController::class, 'apiMobileWmsExecute'])->name('api.mobile-wms.execute');
        Route::get('/api/warehouses', [InventoryController::class, 'apiGetWarehousesAndAreas'])->name('api.warehouses');
        Route::post('/api/warehouses/save', [InventoryController::class, 'apiSaveWarehouse'])->name('api.warehouses.save');
        Route::delete('/api/warehouses/{id}', [InventoryController::class, 'apiDeleteWarehouse'])->name('api.warehouses.delete');
        Route::post('/api/warehouses/areas/save', [InventoryController::class, 'apiSaveStorageArea'])->name('api.warehouses.areas.save');
        Route::delete('/api/warehouses/areas/{id}', [InventoryController::class, 'apiDeleteStorageArea'])->name('api.warehouses.areas.delete');
        Route::get('/api/movement-flows', [InventoryController::class, 'apiGetMovementSupplyFlows'])->name('api.movement-flows');
        Route::post('/api/movement-flows/save', [InventoryController::class, 'apiSaveMovementRoute'])->name('api.movement-flows.save');
        Route::delete('/api/movement-flows/{id}', [InventoryController::class, 'apiDeleteMovementRoute'])->name('api.movement-flows.delete');
        Route::get('/api/uoms', [InventoryController::class, 'apiGetUoms'])->name('api.uoms');
        Route::post('/api/uoms/store', [InventoryController::class, 'apiSaveUom'])->name('api.uoms.store');
        Route::put('/api/uoms/{id}', [InventoryController::class, 'apiUpdateUom'])->name('api.uoms.update');
        Route::post('/api/uoms/{id}/toggle-active', [InventoryController::class, 'apiToggleUomActive'])->name('api.uoms.toggle-active');
        Route::post('/api/uom-categories/store', [InventoryController::class, 'apiSaveUomCategory'])->name('api.uom-categories.store');
        Route::post('/api/uom-categories/{id}/toggle-active', [InventoryController::class, 'apiToggleUomCategoryActive'])->name('api.uom-categories.toggle-active');

        // Inventory JSON API Bridges
        Route::get('/api/stock-in-data', [InventoryController::class, 'apiGetStockInData'])->name('api.stock-in-data');
        Route::post('/api/stock-in/save-draft', [InventoryController::class, 'apiSaveGrnDraft'])->name('api.stock-in.save-draft');
        Route::post('/api/stock-in/{id}/post', [InventoryController::class, 'apiPostGrnDraft'])->name('api.stock-in.post');
        Route::post('/api/stock-in/{id}/cancel', [InventoryController::class, 'apiCancelGrnDraft'])->name('api.stock-in.cancel');
        Route::post('/api/stock-in/{id}/reverse', [InventoryController::class, 'apiReversePostedGrn'])->name('api.stock-in.reverse');
        Route::get('/api/stock-in/three-way-match', [InventoryController::class, 'apiGetThreeWayMatchBoard'])->name('api.stock-in.match-board');
        Route::post('/api/stock-in/{id}/three-way-match', [InventoryController::class, 'apiEvaluateGrnThreeWayMatch'])->name('api.stock-in.three-way-match');
        Route::get('/api/landed-costs', [InventoryController::class, 'apiGetLandedCostVouchers'])->name('api.landed-costs.index');
        Route::post('/api/landed-costs/allocate', [InventoryController::class, 'apiAllocateLandedCost'])->name('api.landed-costs.allocate');
        Route::post('/api/landed-costs/{id}/reverse', [InventoryController::class, 'apiReverseLandedCostVoucher'])->name('api.landed-costs.reverse');
        Route::get('/api/putaway-rules', [InventoryController::class, 'apiGetPutawayRules'])->name('api.putaway-rules.index');
        Route::post('/api/putaway-rules/save', [InventoryController::class, 'apiSavePutawayRule'])->name('api.putaway-rules.save');
        Route::delete('/api/putaway-rules/{id}', [InventoryController::class, 'apiDeletePutawayRule'])->name('api.putaway-rules.delete');
        Route::get('/api/putaway-rules/suggest', [InventoryController::class, 'apiSuggestPutawayBin'])->name('api.putaway-rules.suggest');
        Route::get('/api/stock-out-data', [InventoryController::class, 'apiGetStockOutData'])->name('api.stock-out-data');
        Route::post('/api/stock-out/create-draft', [InventoryController::class, 'apiCreateStockOutDraft'])->name('api.create-stock-out-draft');
        Route::post('/api/stock-out/update-pack', [InventoryController::class, 'apiUpdateStockOutPickPack'])->name('api.update-stock-out-pack');
        Route::post('/api/stock-out/confirm-ship', [InventoryController::class, 'apiConfirmShipStockOut'])->name('api.confirm-ship-stock-out');
        Route::post('/api/stock-out/cancel', [InventoryController::class, 'apiCancelStockOut'])->name('api.cancel-stock-out');
        Route::get('/api/stock-out/waves', [InventoryController::class, 'apiGetOutboundWaves'])->name('api.stock-out.waves.index');
        Route::post('/api/stock-out/waves/create', [InventoryController::class, 'apiCreateOutboundWave'])->name('api.stock-out.waves.create');
        Route::post('/api/stock-out/waves/{id}/release', [InventoryController::class, 'apiReleaseOutboundWave'])->name('api.stock-out.waves.release');
        Route::post('/api/stock-out/waves/{id}/confirm-picks', [InventoryController::class, 'apiConfirmWavePicks'])->name('api.stock-out.waves.confirm-picks');
        Route::post('/api/stock-out/waves/{id}/cancel', [InventoryController::class, 'apiCancelOutboundWave'])->name('api.stock-out.waves.cancel');
        Route::get('/api/stock-out/reservations', [InventoryController::class, 'apiGetStockReservations'])->name('api.stock-out.reservations.index');
        Route::post('/api/stock-out/reservations/create', [InventoryController::class, 'apiCreateStockReservation'])->name('api.stock-out.reservations.create');
        Route::post('/api/stock-out/reservations/{id}/promote', [InventoryController::class, 'apiPromoteStockReservation'])->name('api.stock-out.reservations.promote');
        Route::post('/api/stock-out/reservations/{id}/release', [InventoryController::class, 'apiReleaseStockReservation'])->name('api.stock-out.reservations.release');
        Route::get('/api/stock-out/kit-preview', [InventoryController::class, 'apiPreviewKitExplosion'])->name('api.stock-out.kit-preview');
        Route::get('/api/internal-transfer/{id}/deficits', [InventoryController::class, 'apiGetTransferDeficits'])->name('api.internal-transfer.deficits');
        Route::post('/api/internal-transfer/{id}/convert-deficit-po', [InventoryController::class, 'apiConvertTransferDeficitToPo'])->name('api.internal-transfer.convert-deficit-po');
        Route::get('/api/internal-transfer-data', [InventoryController::class, 'apiGetInternalTransferData'])->name('api.internal-transfer-data');
        Route::get('/api/internal-transfer/branch-stock', [InventoryController::class, 'apiGetTransferBranchStock'])->name('api.transfer-branch-stock');
        Route::get('/api/internal-transfer/low-stock-suggestions', [InventoryController::class, 'apiGetTransferLowStockSuggestions'])->name('api.transfer-low-stock');
        Route::get('/api/internal-transfer/settlement-matrix', [InventoryController::class, 'apiGetInterBranchSettlementMatrix'])->name('api.transfer-settlement-matrix');
        Route::post('/api/internal-transfer/settle', [InventoryController::class, 'apiSettleInterBranchTransfers'])->name('api.transfer-settle');
        Route::get('/api/internal-transfer/{id}', [InventoryController::class, 'apiGetInternalTransferDetail'])->name('api.internal-transfer-detail');
        Route::post('/api/internal-transfer/create-request', [InventoryController::class, 'apiCreateTransferRequest'])->name('api.create-transfer-request');
        Route::post('/api/internal-transfer/create-custom', [InventoryController::class, 'apiCreateCustomTransfer'])->name('api.create-custom-transfer');
        Route::post('/api/internal-transfer/approve', [InventoryController::class, 'apiApproveTransfer'])->name('api.approve-transfer');
        Route::post('/api/internal-transfer/reject', [InventoryController::class, 'apiRejectTransfer'])->name('api.reject-transfer');
        Route::post('/api/internal-transfer/dispatch', [InventoryController::class, 'apiDispatchTransfer'])->name('api.dispatch-transfer');
        Route::post('/api/internal-transfer/receive', [InventoryController::class, 'apiReceiveTransfer'])->name('api.receive-transfer');
        Route::post('/api/internal-transfer/cancel', [InventoryController::class, 'apiCancelTransfer'])->name('api.cancel-transfer');
        Route::get('/api/production-data', [InventoryController::class, 'apiGetProductionData'])->name('api.production-data');
        Route::post('/api/production/create-batch', [InventoryController::class, 'apiCreateProductionOrder'])->name('api.create-production-batch');
        Route::post('/api/production/{id}/transition', [InventoryController::class, 'apiTransitionProductionOrder'])->name('api.production-transition');
        Route::get('/api/production/trace-lot', [InventoryController::class, 'apiTraceProductionLot'])->name('api.production-trace-lot');
        Route::post('/api/production/cancel-batch', [InventoryController::class, 'apiCancelProductionOrder'])->name('api.cancel-production-batch');
        Route::get('/api/waste-expiry-data', [InventoryController::class, 'apiGetWasteExpiryData'])->name('api.waste-expiry-data');
        Route::post('/api/waste/create', [InventoryController::class, 'apiCreateWasteRecord'])->name('api.create-waste-record');
        Route::post('/api/waste/update-status', [InventoryController::class, 'apiUpdateWasteStatus'])->name('api.update-waste-status');
        Route::get('/api/returns', [InventoryController::class, 'apiGetReturns'])->name('api.returns.index');
        Route::post('/api/returns/rma', [InventoryController::class, 'apiCreateCustomerRma'])->name('api.returns.rma.create');
        Route::post('/api/returns/rma/{id}/inspect', [InventoryController::class, 'apiInspectCustomerRma'])->name('api.returns.rma.inspect');
        Route::post('/api/returns/rtv', [InventoryController::class, 'apiCreateVendorRtv'])->name('api.returns.rtv.create');
        Route::get('/api/traceability/serials', [InventoryController::class, 'apiGetSerialNumbers'])->name('api.traceability.serials.index');
        Route::post('/api/traceability/serials', [InventoryController::class, 'apiRegisterSerialNumbers'])->name('api.traceability.serials.register');
        Route::get('/api/traceability/recall-search', [InventoryController::class, 'apiRecallTraceSearch'])->name('api.traceability.recall-search');
        Route::post('/api/traceability/recall-hold', [InventoryController::class, 'apiFlagRecallHold'])->name('api.traceability.recall-hold');
        Route::get('/api/stocks-overview-data', [InventoryController::class, 'apiGetStocksOverviewData'])->name('api.stocks-overview-data');
        Route::post('/api/receive-stock', [InventoryController::class, 'apiReceiveStock'])->name('api.receive-stock');
        Route::get('/api/policies', [InventoryController::class, 'apiGetInventoryPolicies'])->name('api.policies.index');
        Route::post('/api/policies/save', [InventoryController::class, 'apiSaveInventoryPolicy'])->name('api.policies.save');
        Route::delete('/api/policies/{id}', [InventoryController::class, 'apiDeleteInventoryPolicy'])->name('api.policies.delete');
        Route::post('/api/policies/reverse-document', [InventoryController::class, 'apiReverseInventoryDocument'])->name('api.policies.reverse-document');
        Route::get('/api/dashboard/executive', [InventoryController::class, 'apiGetExecutiveDashboard'])->name('api.dashboard.executive');
        Route::get('/api/reports/stock-card', [InventoryController::class, 'apiGetStockCardReport'])->name('api.reports.stock-card');
        Route::get('/api/reports/point-in-time-valuation', [InventoryController::class, 'apiGetPointInTimeValuation'])->name('api.reports.point-in-time');
        Route::get('/api/reports/aging-dead-stock', [InventoryController::class, 'apiGetAgingDeadStockReport'])->name('api.reports.aging-dead-stock');
    });

    // Purchase Operations
    Route::prefix('purchase')->name('purchase.')->group(function () {
        Route::get('/dashboard', [PurchaseController::class, 'dashboard'])->name('dashboard');
        Route::get('/request-quotations', [PurchaseController::class, 'requestQuotations'])->name('request-quotations');
        Route::post('/request-quotations/send-email', [PurchaseController::class, 'sendQuotationEmail'])->name('request-quotations.send-email');
        Route::get('/purchase-orders', [PurchaseController::class, 'purchaseOrders'])->name('purchase-orders');
        Route::get('/vendor-masterlist', [PurchaseController::class, 'vendorMasterlist'])->name('vendor-masterlist');
        Route::get('/api/vendors', [PurchaseController::class, 'apiGetVendors'])->name('api.vendors.index');
        Route::post('/api/vendors/save', [PurchaseController::class, 'apiSaveVendor'])->name('api.vendors.save');
        Route::delete('/api/vendors/{id}', [PurchaseController::class, 'apiDeleteVendor'])->name('api.vendors.delete');
        Route::get('/vendor-bills', [PurchaseController::class, 'vendorBills'])->name('vendor-bills');

        // Purchase JSON API Bridges
        Route::get('/api/orders', [PurchaseController::class, 'apiGetPurchaseOrders'])->name('api.orders');
        Route::post('/api/orders', [PurchaseController::class, 'apiCreatePurchaseOrder'])->name('api.orders.create');
        Route::post('/api/orders/save-draft', [PurchaseController::class, 'apiSavePoDraft'])->name('api.orders.save-draft');
        Route::post('/api/orders/transition-status', [PurchaseController::class, 'apiTransitionPoStatus'])->name('api.orders.transition-status');
        Route::post('/api/orders/record-payment', [PurchaseController::class, 'apiRecordPoPayment'])->name('api.orders.record-payment');
        Route::post('/api/orders/batch-delete', [PurchaseController::class, 'apiBatchDeletePos'])->name('api.orders.batch-delete');
        Route::post('/api/orders/batch-archive', [PurchaseController::class, 'apiBatchArchivePos'])->name('api.orders.batch-archive');
        Route::get('/api/orders/{poNumber}/items', [PurchaseController::class, 'apiGetPoItems'])->name('api.orders.items');

        // RFQ Lifecycle API Bridges
        Route::get('/api/rfq', [PurchaseController::class, 'apiGetRfqs'])->name('api.rfq.index');
        Route::post('/api/rfq/save-draft', [PurchaseController::class, 'apiSaveRfqDraft'])->name('api.rfq.save-draft');
        Route::post('/api/rfq/transition-status', [PurchaseController::class, 'apiTransitionRfqStatus'])->name('api.rfq.transition-status');
        Route::post('/api/rfq/convert-po', [PurchaseController::class, 'apiConvertRfqToPo'])->name('api.rfq.convert-po');
        Route::post('/api/rfq/create-alternatives', [PurchaseController::class, 'apiCreateRfqAlternatives'])->name('api.rfq.create-alternatives');
        Route::get('/api/rfq/group/{groupId}/bids', [PurchaseController::class, 'apiGetRfqGroupBids'])->name('api.rfq.group-bids');
        Route::post('/api/rfq/group/award', [PurchaseController::class, 'apiAwardRfqBids'])->name('api.rfq.group-award');
        Route::post('/api/rfq/batch-delete', [PurchaseController::class, 'apiBatchDeleteRfqs'])->name('api.rfq.batch-delete');
        Route::post('/api/rfq/batch-archive', [PurchaseController::class, 'apiBatchArchiveRfqs'])->name('api.rfq.batch-archive');
    });

    // Alias for root API callers
    Route::post('/api/rfq/transition-status', [PurchaseController::class, 'apiTransitionRfqStatus']);

    // Enterprise Accounting & Finance Module
    Route::prefix('accounting')->name('accounting.')->group(function () {
        Route::get('/dashboard', [AccountingController::class, 'dashboard'])->name('dashboard');
        Route::get('/ap', [AccountingController::class, 'accountsPayable'])->name('ap');
        Route::get('/ar', [AccountingController::class, 'accountsReceivable'])->name('ar');
        Route::get('/cash-bank', [AccountingController::class, 'cashAndBank'])->name('cash-bank');
        Route::get('/general-ledger', [AccountingController::class, 'generalLedger'])->name('gl');
        Route::get('/fixed-assets', [AccountingController::class, 'fixedAssets'])->name('fixed-assets');
        Route::get('/loans', [AccountingController::class, 'loans'])->name('loans');
        Route::get('/tax', [AccountingController::class, 'tax'])->name('tax');
        Route::get('/financial-reports', [AccountingController::class, 'financialReports'])->name('reports');
        Route::get('/configuration', [AccountingController::class, 'configuration'])->name('config');

        // Chart of Accounts APIs
        Route::post('/api/coa/save', [AccountingController::class, 'apiSaveAccount'])->name('api.coa.save');
        Route::delete('/api/coa/{accountId}', [AccountingController::class, 'apiDeleteAccount'])->name('api.coa.delete');

        // General Ledger Journal & Period Control APIs
        Route::post('/api/journals/save', [AccountingController::class, 'apiSaveJournal'])->name('api.journals.save');
        Route::post('/api/journals/{journalId}/transition', [AccountingController::class, 'apiTransitionJournal'])->name('api.journals.transition');
        Route::post('/api/journals/{journalId}/reverse', [AccountingController::class, 'apiReverseJournal'])->name('api.journals.reverse');
        Route::delete('/api/journals/{journalId}', [AccountingController::class, 'apiDeleteJournal'])->name('api.journals.delete');
        Route::post('/api/recurring/{templateId}/execute', [AccountingController::class, 'apiExecuteRecurringTemplate'])->name('api.recurring.execute');
        Route::post('/api/periods/{periodId}/toggle-lock', [AccountingController::class, 'apiTogglePeriodLock'])->name('api.periods.toggle-lock');

        // Configuration, Approvals & Attachments APIs
        Route::post('/api/config/save', [AccountingController::class, 'apiSaveConfiguration'])->name('api.config.save');
        Route::post('/api/approvals/{requestId}/act', [AccountingController::class, 'apiActOnApproval'])->name('api.approvals.act');
        Route::post('/api/attachments/store', [AccountingController::class, 'apiStoreAttachment'])->name('api.attachments.store');

        // Accounts Payable (AP) APIs
        Route::post('/api/ap/bills/save', [AccountingController::class, 'apiSaveVendorBill'])->name('api.ap.bills.save');
        Route::post('/api/ap/payments/save', [AccountingController::class, 'apiSaveVendorPayment'])->name('api.ap.payments.save');
        Route::post('/api/ap/memos/save', [AccountingController::class, 'apiSaveVendorMemo'])->name('api.ap.memos.save');
        Route::get('/api/ap/vendor-ledger', [AccountingController::class, 'apiGetVendorLedger'])->name('api.ap.vendor-ledger');

        // Accounts Receivable (AR) APIs
        Route::post('/api/ar/customers/save', [AccountingController::class, 'apiSaveCustomer'])->name('api.ar.customers.save');
        Route::post('/api/ar/invoices/save', [AccountingController::class, 'apiSaveSalesInvoice'])->name('api.ar.invoices.save');
        Route::post('/api/ar/receipts/save', [AccountingController::class, 'apiSaveCollectionReceipt'])->name('api.ar.receipts.save');
        Route::post('/api/ar/memos/save', [AccountingController::class, 'apiSaveCustomerMemo'])->name('api.ar.memos.save');
        Route::post('/api/ar/checks/{checkId}/bounce', [AccountingController::class, 'apiHandleBouncedCheck'])->name('api.ar.checks.bounce');
        Route::get('/api/ar/customer-ledger', [AccountingController::class, 'apiGetCustomerLedger'])->name('api.ar.customer-ledger');
        Route::post('/api/ar/credit-review/{salesOrderId}', [AccountingController::class, 'apiResolveSalesCreditReview'])->name('api.ar.credit-review');

        // Cash & Bank APIs
        Route::post('/api/cash/banks/save', [AccountingController::class, 'apiSaveBankAccount'])->name('api.cash.banks.save');
        Route::post('/api/cash/transfers/save', [AccountingController::class, 'apiSaveFundTransfer'])->name('api.cash.transfers.save');
        Route::post('/api/cash/advances/save', [AccountingController::class, 'apiIssueEmployeeAdvance'])->name('api.cash.advances.save');
        Route::post('/api/cash/advances/liquidate', [AccountingController::class, 'apiLiquidateEmployeeAdvance'])->name('api.cash.advances.liquidate');
        Route::post('/api/cash/checks/{checkId}/clear', [AccountingController::class, 'apiClearPdcCheck'])->name('api.cash.checks.clear');
        Route::post('/api/cash/recon/save', [AccountingController::class, 'apiReconcileBankStatement'])->name('api.cash.recon.save');

        // Wave 3: Fixed Assets APIs
        Route::post('/api/fixed-assets/save', [AccountingController::class, 'apiSaveFixedAsset'])->name('api.fixed-assets.save');
        Route::post('/api/fixed-assets/depreciate', [AccountingController::class, 'apiPostFixedAssetDepreciation'])->name('api.fixed-assets.depreciate');
        Route::post('/api/fixed-assets/{assetId}/dispose', [AccountingController::class, 'apiDisposeFixedAsset'])->name('api.fixed-assets.dispose');

        // Wave 3: Loans & Debt Facilities APIs
        Route::post('/api/loans/save', [AccountingController::class, 'apiSaveLoan'])->name('api.loans.save');
        Route::post('/api/loans/{loanId}/payment', [AccountingController::class, 'apiRecordLoanPayment'])->name('api.loans.payment');

        // Wave 3: GL Inquiry, Recurring Templates & Period Close
        Route::get('/api/gl/inquiry', [AccountingController::class, 'apiGetGlInquiry'])->name('api.gl.inquiry');
        Route::post('/api/gl/recurring-templates/save', [AccountingController::class, 'apiSaveRecurringTemplate'])->name('api.gl.recurring.save');
        Route::post('/api/gl/recurring-templates/run', [AccountingController::class, 'apiRunRecurringTemplates'])->name('api.gl.recurring.run');
        Route::post('/api/gl/period-close/checklist', [AccountingController::class, 'apiUpdatePeriodChecklist'])->name('api.gl.period-close.checklist');
        Route::post('/api/gl/year-end-close', [AccountingController::class, 'apiExecuteYearEndClosing'])->name('api.gl.year-end-close');

        // Wave 4: Tax & Financial Reports APIs
        Route::get('/api/reports/tax', [AccountingController::class, 'apiGetTaxReport'])->name('api.reports.tax');
        Route::get('/api/reports/financial', [AccountingController::class, 'apiGetFinancialReport'])->name('api.reports.financial');
        Route::post('/api/landed-cost/allocate', [AccountingController::class, 'apiAllocateLandedCost'])->name('api.landed-cost.allocate');
    });


    // Settings (Business Configuration)
    Route::prefix('config')->name('config.')->group(function () {
        Route::get('/business-settings', [\App\Http\Controllers\BusinessSettingsController::class, 'index'])->name('business-settings');
        Route::get('/companies-branches', [\App\Http\Controllers\BusinessSettingsController::class, 'companiesBranchesIndex'])->name('companies-branches.index');
        Route::post('/companies-branches', [\App\Http\Controllers\BusinessSettingsController::class, 'storeCompany'])->name('companies-branches.store');
        Route::get('/companies-branches/{id}', [\App\Http\Controllers\BusinessSettingsController::class, 'showCompany'])->name('companies-branches.show');
        Route::put('/companies-branches/{id}', [\App\Http\Controllers\BusinessSettingsController::class, 'updateCompany'])->name('companies-branches.update');
        Route::delete('/companies-branches/{id}', [\App\Http\Controllers\BusinessSettingsController::class, 'destroyCompany'])->name('companies-branches.destroy');
        Route::post('/companies-branches/{id}/toggle-status', [\App\Http\Controllers\BusinessSettingsController::class, 'toggleCompanyStatus'])->name('companies-branches.toggle');
        Route::post('/business-settings/general', [\App\Http\Controllers\BusinessSettingsController::class, 'updateGeneral'])->name('business-settings.general');
        Route::post('/business-settings/legal', [\App\Http\Controllers\BusinessSettingsController::class, 'updateLegalHub'])->name('business-settings.legal');
        Route::post('/business-settings/hierarchy', [\App\Http\Controllers\BusinessSettingsController::class, 'updateHierarchy'])->name('business-settings.hierarchy');
        Route::post('/business-settings/documents', [\App\Http\Controllers\BusinessSettingsController::class, 'storeDocument'])->name('business-settings.documents.store');
        Route::delete('/business-settings/documents/{id}', [\App\Http\Controllers\BusinessSettingsController::class, 'destroyDocument'])->name('business-settings.documents.destroy');
        Route::post('/business-settings/branches', [\App\Http\Controllers\BusinessSettingsController::class, 'storeBranch'])->name('business-settings.branches.store');
        Route::put('/business-settings/branches/{id}', [\App\Http\Controllers\BusinessSettingsController::class, 'updateBranch'])->name('business-settings.branches.update');
        Route::delete('/business-settings/branches/{id}', [\App\Http\Controllers\BusinessSettingsController::class, 'destroyBranch'])->name('business-settings.branches.destroy');
        Route::delete('/companies-branches/branches/{id}', [\App\Http\Controllers\BusinessSettingsController::class, 'destroyBranch'])->name('companies-branches.branches.destroy');
        Route::post('/business-settings/branches/{id}/toggle-status', [\App\Http\Controllers\BusinessSettingsController::class, 'toggleBranchStatus'])->name('business-settings.branches.toggle');
    });
    Route::get('/business-settings', fn() => redirect()->route('config.business-settings'))->name('business-settings');

    // Context Switcher & Default Landing Location
    Route::post('/context/switch', [\App\Http\Controllers\ContextSwitcherController::class, 'switch'])->name('context.switch');
    Route::post('/context/scope', [\App\Http\Controllers\ContextSwitcherController::class, 'updateScope'])->name('context.scope');
    Route::post('/context/default-landing', [\App\Http\Controllers\ContextSwitcherController::class, 'setDefaultLanding'])->name('context.default-landing');

    // Header Popover Notifications
    Route::post('/notifications/{id}/read', [\App\Http\Controllers\NotificationController::class, 'markRead'])->name('notifications.read');
    Route::post('/notifications/read-all', [\App\Http\Controllers\NotificationController::class, 'markAllRead'])->name('notifications.read-all');

    // User Account Settings
    Route::get('/account-settings', [ConfigController::class, 'accountSettings'])->name('account-settings');
    Route::post('/account-settings/profile', [ConfigController::class, 'updateProfile'])->name('account-settings.profile');
    Route::post('/account-settings/password', [ConfigController::class, 'updatePassword'])->name('account-settings.password');

    // Credits & Support
    Route::prefix('credits')->name('credits.')->group(function () {
        Route::get('/tickets', [CreditsController::class, 'tickets'])->name('tickets');
        Route::get('/developers', [CreditsController::class, 'developers'])->name('developers');
    });

    // ==========================================
    // DOLE-Aligned Employee Self-Service (ESS) Portal
    // ==========================================
    Route::prefix('ess')->name('ess.')->middleware('ess.employee')->group(function () {
        Route::get('/dashboard', [\App\Http\Controllers\Ess\EssDashboardController::class, 'index'])->name('dashboard');
        Route::get('/dtr', [\App\Http\Controllers\Ess\EssAttendanceController::class, 'dtrIndex'])->name('dtr');
        Route::post('/dtr/correction', [\App\Http\Controllers\Ess\EssAttendanceController::class, 'submitCorrection'])->name('dtr.correction');
        Route::get('/dtr/export-pdf', [\App\Http\Controllers\Ess\EssAttendanceController::class, 'exportPdf'])->name('dtr.export-pdf');

        Route::get('/schedule', [\App\Http\Controllers\Ess\EssScheduleController::class, 'index'])->name('schedule');
        Route::post('/schedule/swap', [\App\Http\Controllers\Ess\EssScheduleController::class, 'submitSwap'])->name('schedule.swap');
        Route::post('/schedule/adjustment', [\App\Http\Controllers\Ess\EssScheduleController::class, 'submitAdjustment'])->name('schedule.adjustment');

        Route::get('/leave', [\App\Http\Controllers\Ess\EssLeaveController::class, 'index'])->name('leave');
        Route::post('/leave/store', [\App\Http\Controllers\Ess\EssLeaveController::class, 'store'])->name('leave.store');
        Route::post('/leave/{id}/cancel', [\App\Http\Controllers\Ess\EssLeaveController::class, 'cancel'])->name('leave.cancel');

        Route::get('/requests', [\App\Http\Controllers\Ess\EssRequestController::class, 'index'])->name('requests');
        Route::post('/requests/overtime', [\App\Http\Controllers\Ess\EssRequestController::class, 'storeOvertime'])->name('requests.overtime');
        Route::post('/requests/official-business', [\App\Http\Controllers\Ess\EssRequestController::class, 'storeOfficialBusiness'])->name('requests.official-business');
        Route::post('/requests/undertime', [\App\Http\Controllers\Ess\EssRequestController::class, 'storeUndertime'])->name('requests.undertime');
        Route::post('/requests/{id}/cancel', [\App\Http\Controllers\Ess\EssRequestController::class, 'cancel'])->name('requests.cancel');
        Route::get('/requests/{id}/timeline', [\App\Http\Controllers\Ess\EssRequestController::class, 'timeline'])->name('requests.timeline');

        Route::get('/payroll', [\App\Http\Controllers\Ess\EssPayrollController::class, 'index'])->name('payroll');
        Route::get('/payroll/records/{id}/pdf', [\App\Http\Controllers\Ess\EssPayrollController::class, 'exportPdf'])->name('payroll.record-pdf');
        Route::get('/payroll/{id}/pdf', [\App\Http\Controllers\Ess\EssPayrollController::class, 'exportPdf'])->name('payroll.pdf');
        Route::post('/payroll/dispute', [\App\Http\Controllers\Ess\EssPayrollController::class, 'submitDispute'])->name('payroll.dispute');
        Route::post('/payroll/{id}/inquiry', [\App\Http\Controllers\Ess\EssPayrollController::class, 'submitInquiry'])->name('payroll.inquiry');

        Route::get('/profile', [\App\Http\Controllers\Ess\EssProfileController::class, 'index'])->name('profile');
        Route::post('/profile/update-contact', [\App\Http\Controllers\Ess\EssProfileController::class, 'updateContact'])->name('profile.update-contact');
        Route::post('/profile/coe-request', [\App\Http\Controllers\Ess\EssProfileController::class, 'coeRequest'])->name('profile.coe-request');
        Route::post('/profile/upload-document', [\App\Http\Controllers\Ess\EssProfileController::class, 'uploadDocument'])->name('profile.upload-document');

        Route::get('/helpdesk', [\App\Http\Controllers\Ess\EssHelpdeskController::class, 'index'])->name('helpdesk');
        Route::post('/helpdesk/ticket', [\App\Http\Controllers\Ess\EssHelpdeskController::class, 'storeTicket'])->name('helpdesk.ticket');
        Route::get('/helpdesk/ticket/{id}', [\App\Http\Controllers\Ess\EssHelpdeskController::class, 'showTicket'])->name('helpdesk.ticket.show');
        Route::post('/helpdesk/ticket/{id}/reply', [\App\Http\Controllers\Ess\EssHelpdeskController::class, 'replyTicket'])->name('helpdesk.reply');
    });
});
