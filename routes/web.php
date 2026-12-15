<?php

use App\Http\Controllers\AccountingController;
use App\Http\Controllers\Admin\AnalysisPackageAdminController;
use App\Http\Controllers\Admin\AnalysisTypeAdminController;
use App\Http\Controllers\Admin\AssignmentAdminController;
use App\Http\Controllers\Admin\ControlledFormAdminController;
use App\Http\Controllers\Admin\ControlNumberAdminController;
use App\Http\Controllers\Admin\DocumentAuditAdminController;
use App\Http\Controllers\Admin\EmailSettingsAdminController;
use App\Http\Controllers\Admin\HistoryAccessAdminController;
use App\Http\Controllers\Admin\PrintHistoryAdminController;
use App\Http\Controllers\Admin\UserAdminController;
use App\Http\Controllers\AnalystController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\EmailLogController;
use App\Http\Controllers\HistoryController;
use App\Http\Controllers\IntakeController;
use App\Http\Controllers\NotificationController;
use App\Http\Controllers\ReceivingBulkOrderController;
use App\Http\Controllers\ReceivingController;
use App\Http\Controllers\ReceivingCustomerController;
use App\Http\Controllers\ReviewController;
use Illuminate\Support\Facades\Route;

Route::redirect('/', '/login')->name('home');

Route::middleware('throttle:20,1')->prefix('intake')->name('intake.')->group(function () {
    Route::get('/', [IntakeController::class, 'index'])->name('index');
    Route::get('/customers/suggest', [IntakeController::class, 'suggestCustomers'])->name('customers.suggest');
    Route::post('/lookup', [IntakeController::class, 'lookup'])->name('lookup');
    Route::get('/create', [IntakeController::class, 'create'])->name('create');
    Route::post('/job-orders', [IntakeController::class, 'store'])->name('store');
    Route::get('/success/{jobOrder}', [IntakeController::class, 'success'])->name('success');
});

Route::middleware(['auth', 'verified'])->group(function () {
    Route::get('/dashboard', DashboardController::class)->name('dashboard');

    Route::post('/notifications/read-all', [NotificationController::class, 'markAllRead'])->name('notifications.read-all');
    Route::post('/notifications/{id}/read', [NotificationController::class, 'markRead'])->name('notifications.read');

    Route::post('/email-logs/{emailLog}/resend', [EmailLogController::class, 'resend'])
        ->middleware(['role:receiving', 'throttle:10,1'])
        ->name('email-logs.resend');

    Route::middleware('history.access')->prefix('history')->name('history.')->group(function () {
        Route::get('/', [HistoryController::class, 'index'])->name('index');
        Route::get('/{jobOrder}', [HistoryController::class, 'show'])->name('show');
        Route::get('/{jobOrder}/print', [HistoryController::class, 'print'])->name('print');
        Route::get('/{jobOrder}/pdf', [HistoryController::class, 'pdf'])->name('pdf');
        Route::get('/{jobOrder}/result-report', [HistoryController::class, 'resultReport'])->name('result-report');
        Route::get('/{jobOrder}/combined-pdf', [HistoryController::class, 'combinedPdf'])->name('combined-pdf');
    });

    Route::middleware('role:receiving')->prefix('customers')->name('customers.')->group(function () {
        Route::get('/', [ReceivingCustomerController::class, 'index'])->name('index');
        Route::patch('/{customer}', [ReceivingCustomerController::class, 'update'])->name('update');
    });

    Route::middleware('role:receiving')->prefix('receiving')->name('receiving.')->group(function () {
        Route::get('/', [ReceivingController::class, 'index'])->name('index');
        Route::post('/receive-batch', [ReceivingController::class, 'receiveBatch'])->name('receive-batch');
        Route::get('/bulk-orders', [ReceivingBulkOrderController::class, 'index'])->name('bulk-orders.index');
        Route::get('/bulk-orders/create', [ReceivingBulkOrderController::class, 'create'])->name('bulk-orders.create');
        Route::post('/bulk-orders', [ReceivingBulkOrderController::class, 'store'])->name('bulk-orders.store');
        Route::post('/bulk-orders/draft', [ReceivingBulkOrderController::class, 'saveDraft'])->name('bulk-orders.draft');
        Route::get('/bulk-orders/{jobOrder}/edit', [ReceivingBulkOrderController::class, 'edit'])->name('bulk-orders.edit');
        Route::post('/bulk-orders/{jobOrder}/draft', [ReceivingBulkOrderController::class, 'saveDraft'])->name('bulk-orders.draft.update');
        Route::get('/{jobOrder}/attachment', [ReceivingBulkOrderController::class, 'downloadAttachment'])->name('attachment');
        Route::get('/{jobOrder}/samples/print', [ReceivingController::class, 'printSamples'])->name('samples.print');
        Route::get('/{jobOrder}/samples', [ReceivingController::class, 'editSamples'])->name('samples.edit');
        Route::patch('/{jobOrder}/samples', [ReceivingController::class, 'updateSamples'])->name('samples.update');
        Route::get('/{jobOrder}', [ReceivingController::class, 'show'])->name('show');
        Route::patch('/{jobOrder}/pricing', [ReceivingController::class, 'updatePricing'])->name('pricing');
        Route::post('/{jobOrder}/analyses/packages', [ReceivingController::class, 'addPackage'])->name('analyses.packages.store');
        Route::post('/{jobOrder}/analyses/types', [ReceivingController::class, 'addAnalysisType'])->name('analyses.types.store');
        Route::delete('/{jobOrder}/analyses/packages/{packageLink}', [ReceivingController::class, 'removePackage'])->name('analyses.packages.destroy');
        Route::delete('/{jobOrder}/analyses/{analysis}', [ReceivingController::class, 'removeAnalysis'])->name('analyses.destroy');
        Route::patch('/{jobOrder}/lab-services', [ReceivingController::class, 'updateLabServices'])->name('lab-services');
        Route::post('/{jobOrder}/lab-services/ready', [ReceivingController::class, 'markLabServicesReady'])->name('lab-services.ready');
        Route::post('/{jobOrder}/receive', [ReceivingController::class, 'receive'])->name('receive');
        Route::get('/{jobOrder}/print', [ReceivingController::class, 'print'])->name('print');
        Route::get('/{jobOrder}/pdf', [ReceivingController::class, 'pdf'])->name('pdf');
    });

    Route::middleware('role:accounting')->prefix('accounting')->name('accounting.')->group(function () {
        Route::get('/', [AccountingController::class, 'index'])->name('index');
        Route::get('/export', [AccountingController::class, 'export'])->name('export');
    });

    Route::middleware('role:analyst')->prefix('analyst')->name('analyst.')->group(function () {
        Route::get('/', [AnalystController::class, 'index'])->name('index');
        Route::post('/tasks/{analysis}/draft', [AnalystController::class, 'saveDraft'])->name('draft');
        Route::patch('/tasks/{analysis}/performed-at', [AnalystController::class, 'updatePerformedAt'])->name('performed-at');
        Route::post('/tasks/{analysis}/complete', [AnalystController::class, 'complete'])->name('complete');
        Route::post('/job-orders/{jobOrder}/complete-sample', [AnalystController::class, 'completeSample'])->name('complete-sample');
        Route::post('/job-orders/{jobOrder}/submit-for-review', [AnalystController::class, 'submitForReview'])->name('submit-for-review');
        Route::patch('/job-orders/{jobOrder}/samples/{sample}', [AnalystController::class, 'updateSampleDescription'])->name('samples.update-description');
        Route::patch('/job-orders/{jobOrder}/client-facility', [AnalystController::class, 'updateClientFacility'])->name('client-facility');
        Route::patch('/job-orders/{jobOrder}/result-facts', [AnalystController::class, 'updateResultFacts'])->name('result-facts');
        Route::patch('/job-orders/{jobOrder}/report-date', [AnalystController::class, 'updateReportDate'])->name('report-date');
        Route::put('/job-orders/{jobOrder}/result-signatories', [AnalystController::class, 'updateResultSignatories'])->name('result-signatories');
        Route::put('/job-orders/{jobOrder}/result-footer', [AnalystController::class, 'updateResultFooter'])->name('result-footer');
        Route::get('/job-orders/{jobOrder}/result-report', [AnalystController::class, 'resultReport'])->name('result-report');
        Route::get('/tasks/{analysis}/report', [AnalystController::class, 'report'])->name('report');
        Route::get('/tasks/{analysis}/combined-pdf', [AnalystController::class, 'combinedPdf'])->name('combined-pdf');
        Route::get('/tasks/{analysis}/pdf', [AnalystController::class, 'pdf'])->name('pdf');
        Route::get('/controlled-revisions/{revision}', [AnalystController::class, 'controlledRevision'])->name('controlled-revisions.show');
    });

    Route::middleware('role:head_analysis')->prefix('head')->name('head.')->group(function () {
        Route::get('/', [ReviewController::class, 'index'])->name('index');
        Route::get('/jo', [ReviewController::class, 'joIndex'])->name('jo');
        Route::get('/results', [ReviewController::class, 'resultsIndex'])->name('results');
        Route::post('/approve-batch', [ReviewController::class, 'approveJobOrderBatch'])->name('approve-batch');
        Route::post('/sign-batch', [ReviewController::class, 'signBatch'])->name('sign-batch');
        Route::get('/{jobOrder}', [ReviewController::class, 'show'])->name('show');
        Route::post('/{jobOrder}/approve', [ReviewController::class, 'approveJobOrder'])->name('approve');
        Route::post('/{jobOrder}/sign', [ReviewController::class, 'sign'])->name('sign');
        Route::post('/{jobOrder}/return', [ReviewController::class, 'returnAnalyses'])->name('return');
        Route::get('/{jobOrder}/print', [ReviewController::class, 'print'])->name('print');
        Route::get('/{jobOrder}/pdf', [ReviewController::class, 'pdf'])->name('pdf');
        Route::get('/{jobOrder}/result-report', [ReviewController::class, 'resultReport'])->name('result-report');
        Route::get('/{jobOrder}/combined-pdf', [ReviewController::class, 'combinedPdf'])->name('combined-pdf');
        Route::get('/{jobOrder}/controlled-revisions/{revision}', [ReviewController::class, 'resultControlledRevision'])->name('controlled-revisions.show');
        Route::get('/{jobOrder}/result-pdf/{analysis}', [ReviewController::class, 'resultPdf'])->name('result-pdf');
    });

    Route::middleware('role:admin')->prefix('admin')->name('admin.')->group(function () {
        Route::get('/users', [UserAdminController::class, 'index'])->name('users');
        Route::post('/users', [UserAdminController::class, 'store'])->name('users.store');
        Route::patch('/users/{user}', [UserAdminController::class, 'update'])->name('users.update');

        Route::get('/prices', [AnalysisTypeAdminController::class, 'index'])->name('prices');
        Route::post('/prices/categories', [AnalysisTypeAdminController::class, 'storeCategory'])->name('prices.categories.store');
        Route::patch('/prices/categories/{category}', [AnalysisTypeAdminController::class, 'updateCategory'])->name('prices.categories.update');
        Route::delete('/prices/categories/{category}', [AnalysisTypeAdminController::class, 'destroyCategory'])->name('prices.categories.destroy');
        Route::post('/prices', [AnalysisTypeAdminController::class, 'store'])->name('prices.store');
        Route::patch('/prices/{analysisType}', [AnalysisTypeAdminController::class, 'update'])->name('prices.update');
        Route::delete('/prices/{analysisType}', [AnalysisTypeAdminController::class, 'destroy'])->name('prices.destroy');

        Route::get('/packages', [AnalysisPackageAdminController::class, 'index'])->name('packages');
        Route::post('/packages', [AnalysisPackageAdminController::class, 'store'])->name('packages.store');
        Route::put('/packages/{package}', [AnalysisPackageAdminController::class, 'update'])->name('packages.update');
        Route::delete('/packages/{package}', [AnalysisPackageAdminController::class, 'destroy'])->name('packages.destroy');

        Route::get('/result-panels', [ControlledFormAdminController::class, 'resultPanels'])->name('result-panels');

        Route::get('/assignments', [AssignmentAdminController::class, 'index'])->name('assignments');
        Route::put('/assignments/{user}', [AssignmentAdminController::class, 'update'])->name('assignments.update');

        Route::get('/history-access', [HistoryAccessAdminController::class, 'edit'])->name('history-access');
        Route::put('/history-access', [HistoryAccessAdminController::class, 'update'])->name('history-access.update');

        Route::get('/control-number', [ControlNumberAdminController::class, 'edit'])->name('control-number');
        Route::put('/control-number', [ControlNumberAdminController::class, 'update'])->name('control-number.update');

        Route::get('/email-settings', [EmailSettingsAdminController::class, 'edit'])->name('email-settings');
        Route::put('/email-settings', [EmailSettingsAdminController::class, 'update'])->name('email-settings.update');
        Route::post('/email-settings/test', [EmailSettingsAdminController::class, 'test'])->name('email-settings.test');

        Route::get('/controlled-forms', [ControlledFormAdminController::class, 'index'])->name('controlled-forms.index');
        Route::post('/controlled-forms', [ControlledFormAdminController::class, 'store'])->name('controlled-forms.store');
        Route::get('/controlled-forms/{controlledForm}', [ControlledFormAdminController::class, 'show'])->name('controlled-forms.show');
        Route::put('/controlled-forms/{controlledForm}', [ControlledFormAdminController::class, 'update'])->name('controlled-forms.update');
        Route::post('/controlled-forms/{controlledForm}/revisions', [ControlledFormAdminController::class, 'storeRevision'])->name('controlled-forms.revisions.store');
        Route::post('/controlled-forms/{controlledForm}/revisions/{revision}/file', [ControlledFormAdminController::class, 'uploadRevisionFile'])->name('controlled-forms.revisions.file');
        Route::post('/controlled-forms/{controlledForm}/revisions/{revision}/transition', [ControlledFormAdminController::class, 'transition'])->name('controlled-forms.revisions.transition');
        Route::get('/controlled-forms/{controlledForm}/revisions/{revision}/designer', [ControlledFormAdminController::class, 'designer'])->name('form-designer.show');
        Route::put('/controlled-forms/{controlledForm}/revisions/{revision}/fields', [ControlledFormAdminController::class, 'saveFields'])->name('form-designer.fields');
        Route::post('/controlled-forms/{controlledForm}/revisions/{revision}/import-blueprint', [ControlledFormAdminController::class, 'importBlueprint'])->name('form-designer.import-blueprint');
        Route::get('/controlled-forms/{controlledForm}/revisions/{revision}/canonical', [ControlledFormAdminController::class, 'canonical'])->name('controlled-forms.revisions.canonical');
        Route::get('/controlled-forms/{controlledForm}/revisions/{revision}/original', [ControlledFormAdminController::class, 'original'])->name('controlled-forms.revisions.original');
        Route::get('/controlled-forms/{controlledForm}/revisions/{revision}/preview', [ControlledFormAdminController::class, 'preview'])->name('controlled-forms.revisions.preview');
        Route::post('/controlled-forms/{controlledForm}/revisions/{revision}/preview', [ControlledFormAdminController::class, 'preview'])->name('controlled-forms.revisions.preview.post');
        Route::get('/controlled-forms/{controlledForm}/revisions/{revision}/calibration', [ControlledFormAdminController::class, 'calibration'])->name('controlled-forms.revisions.calibration');

        Route::get('/print-history', [PrintHistoryAdminController::class, 'index'])->name('print-history.index');
        Route::get('/document-audit', [DocumentAuditAdminController::class, 'index'])->name('document-audit.index');

    });
});

require __DIR__.'/settings.php';
