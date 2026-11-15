<?php

use App\Http\Controllers\ClientController;
use App\Http\Controllers\ClientAreaController;
use App\Http\Controllers\ComplianceController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\DigitalChannelController;
use App\Http\Controllers\GoogleWorkspaceController;
use App\Http\Controllers\InterventionController;
use App\Http\Controllers\ProcessController;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\ProjectController;
use App\Http\Controllers\SurveyController;
use App\Http\Controllers\TechCensusController;
use App\Http\Controllers\UserController;
use Illuminate\Support\Facades\Route;

Route::get('/', function () {
    if (auth()->check()) {
        return redirect()->route('dashboard');
    }

    return redirect()->route('login');
});

Route::get('/dashboard', [DashboardController::class, 'index'])
    ->middleware(['auth', 'verified'])
    ->name('dashboard');
Route::get('/dashboard/export-csv', [DashboardController::class, 'exportCsv'])
    ->middleware(['auth', 'verified'])
    ->name('dashboard.export-csv');
Route::get('/dashboard/export-xlsx', [DashboardController::class, 'exportXlsx'])
    ->middleware(['auth', 'verified'])
    ->name('dashboard.export-xlsx');
Route::post('/dashboard/preset', [DashboardController::class, 'savePreset'])
    ->middleware(['auth', 'verified'])
    ->name('dashboard.preset.save');
Route::get('/dashboard/preset', [DashboardController::class, 'applyPreset'])
    ->middleware(['auth', 'verified'])
    ->name('dashboard.preset.apply');

Route::middleware('auth')->group(function () {
    Route::get('/area-cliente', [ClientAreaController::class, 'index'])
        ->middleware('role:client')
        ->name('client-area.index');

    Route::get('/profile', [ProfileController::class, 'edit'])->name('profile.edit');
    Route::patch('/profile', [ProfileController::class, 'update'])->name('profile.update');
    Route::delete('/profile', [ProfileController::class, 'destroy'])->name('profile.destroy');
    Route::get('/google-workspace/connect', [GoogleWorkspaceController::class, 'connect'])
        ->middleware('role:admin,collaborator')
        ->name('google-workspace.connect');
    Route::get('/google-workspace/callback', [GoogleWorkspaceController::class, 'callback'])
        ->middleware('role:admin,collaborator')
        ->name('google-workspace.callback');
    Route::post('/google-workspace/disconnect', [GoogleWorkspaceController::class, 'disconnect'])
        ->middleware('role:admin,collaborator')
        ->name('google-workspace.disconnect');

    Route::resource('clients', ClientController::class)->middleware('role:admin,collaborator');
    Route::resource('users', UserController::class)->except(['show'])->middleware('role:admin');

    Route::get('/projects', [ProjectController::class, 'index'])
        ->middleware('role:admin,collaborator,client')
        ->name('projects.index');
    Route::get('/projects/create', [ProjectController::class, 'create'])
        ->middleware('role:admin,collaborator')
        ->name('projects.create');
    Route::post('/projects', [ProjectController::class, 'store'])
        ->middleware('role:admin,collaborator')
        ->name('projects.store');
    Route::get('/projects/{project}/edit', [ProjectController::class, 'edit'])
        ->middleware('role:admin,collaborator')
        ->name('projects.edit');
    Route::patch('/projects/{project}', [ProjectController::class, 'update'])
        ->middleware('role:admin,collaborator')
        ->name('projects.update');
    Route::delete('/projects/{project}', [ProjectController::class, 'destroy'])
        ->middleware('role:admin,collaborator')
        ->name('projects.destroy');
    Route::get('/projects/{project}', [ProjectController::class, 'show'])
        ->middleware('role:admin,collaborator,client')
        ->name('projects.show');

    Route::get('/projects/{project}/actions-board', [ProjectController::class, 'actionsBoard'])->name('projects.actions-board');
    Route::post('/projects/{project}/actions-board/actions', [ProjectController::class, 'storeAction'])->middleware('role:admin,collaborator')->name('projects.actions-board.actions.store');
    Route::patch('/projects/{project}/actions-board/actions/{actionPlan}', [ProjectController::class, 'updateAction'])->middleware('role:admin,collaborator')->name('projects.actions-board.actions.update');
    Route::delete('/projects/{project}/actions-board/actions/{actionPlan}', [ProjectController::class, 'destroyAction'])->middleware('role:admin,collaborator')->name('projects.actions-board.actions.destroy');
    Route::post('/projects/{project}/actions-board/actions/bulk-update', [ProjectController::class, 'bulkUpdateActions'])->middleware('role:admin,collaborator')->name('projects.actions-board.actions.bulk-update');
    Route::post('/projects/{project}/actions-board/preset', [ProjectController::class, 'saveActionsBoardPreset'])->name('projects.actions-board.preset.save');
    Route::get('/projects/{project}/actions-board/preset', [ProjectController::class, 'applyActionsBoardPreset'])->name('projects.actions-board.preset.apply');
    Route::post('/projects/{project}/send-update-email', [ProjectController::class, 'sendUpdateEmail'])->middleware('role:admin,collaborator')->name('projects.send-update-email');
    Route::get('/drive/browse', [ProjectController::class, 'browseDrive'])->middleware('role:admin,collaborator')->name('drive.browse');
    Route::post('/projects/{project}/contract-plan/upload', [ProjectController::class, 'uploadContractPlan'])->middleware('role:admin,collaborator')->name('projects.contract-plan.upload');
    Route::delete('/projects/{project}/contract-plan/{contractUpload}', [ProjectController::class, 'deleteContractUpload'])->middleware('role:admin,collaborator')->name('projects.contract-plan.destroy');
    Route::post('/projects/{project}/contract-plan/{contractUpload}/suggestions', [ProjectController::class, 'generateContractSuggestions'])->middleware('role:admin,collaborator')->name('projects.contract-plan.suggestions');
    Route::post('/projects/{project}/grant-practice/analyze', [ProjectController::class, 'analyzeClosedPractice'])->middleware('role:admin,collaborator')->name('projects.grant-practice.analyze');
    Route::post('/projects/{project}/grant-checklists', [ProjectController::class, 'storeGrantChecklist'])->middleware('role:admin,collaborator')->name('projects.grant-checklists.store');
    Route::patch('/projects/{project}/grant-checklists/{checklist}', [ProjectController::class, 'updateGrantChecklist'])->middleware('role:admin,collaborator')->name('projects.grant-checklists.update');
    Route::delete('/projects/{project}/grant-checklists/{checklist}', [ProjectController::class, 'deleteGrantChecklist'])->middleware('role:admin,collaborator')->name('projects.grant-checklists.destroy');
    Route::post('/projects/{project}/grant-checklists/{checklist}/upload-drive', [ProjectController::class, 'uploadGrantChecklistFile'])->middleware('role:admin,collaborator')->name('projects.grant-checklists.upload-drive');
    Route::get('/projects/{project}/ascolto', [SurveyController::class, 'show'])->middleware('role:admin,collaborator,client')->name('projects.ascolto');
    Route::post('/projects/{project}/survey', [SurveyController::class, 'store'])->middleware('role:admin,collaborator')->name('projects.survey.store');
    Route::post('/projects/{project}/survey/assist', [SurveyController::class, 'assistCompilation'])->middleware('role:admin,collaborator')->name('projects.survey.assist');
    Route::post('/projects/{project}/survey/finalize', [SurveyController::class, 'finalize'])->middleware('role:admin,collaborator')->name('projects.survey.finalize');
    Route::get('/projects/{project}/tech-census', [TechCensusController::class, 'index'])->middleware('role:admin,collaborator,client')->name('projects.tech-census.index');
    Route::post('/projects/{project}/tech-census', [TechCensusController::class, 'store'])->middleware('role:admin,collaborator')->name('projects.tech-census.store');
    Route::post('/projects/{project}/tech-census/{techCensus}', [TechCensusController::class, 'update'])->middleware('role:admin,collaborator')->name('projects.tech-census.update');
    Route::get('/projects/{project}/tech-census/{techCensus}/quote', [TechCensusController::class, 'downloadQuote'])->middleware('role:admin,collaborator,client')->name('projects.tech-census.quote.download');
    Route::get('/projects/{project}/tech-census/{techCensus}/quote/preview', [TechCensusController::class, 'previewQuote'])->middleware('role:admin,collaborator,client')->name('projects.tech-census.quote.preview');
    Route::get('/projects/{project}/tech-census/export-pdf', [TechCensusController::class, 'exportPdf'])->middleware('role:admin,collaborator,client')->name('projects.tech-census.export-pdf');
    Route::post('/projects/{project}/digital-channels', [DigitalChannelController::class, 'store'])->middleware('role:admin,collaborator')->name('projects.digital-channels.store');
    Route::post('/projects/{project}/digital-channels/{digitalChannel}', [DigitalChannelController::class, 'update'])->middleware('role:admin,collaborator')->name('projects.digital-channels.update');
    Route::get('/projects/{project}/processes', [ProcessController::class, 'index'])->middleware('role:admin,collaborator,client')->name('projects.processes.index');
    Route::post('/projects/{project}/processes', [ProcessController::class, 'store'])->middleware('role:admin,collaborator')->name('projects.processes.store');
    Route::patch('/projects/{project}/processes/{process}', [ProcessController::class, 'update'])->middleware('role:admin,collaborator')->name('projects.processes.update');
    Route::match(['post', 'patch'], '/projects/{project}/processes/coding-convention', [ProcessController::class, 'updateCodingConvention'])->middleware('role:admin,collaborator')->name('projects.processes.coding-convention.update');
    Route::post('/projects/{project}/processes/org-chart', [ProcessController::class, 'uploadOrgChart'])->middleware('role:admin,collaborator')->name('projects.processes.org-chart.upload');
    Route::post('/projects/{project}/processes/org-chart/generate', [ProcessController::class, 'generateOrgChartFromData'])->middleware('role:admin,collaborator')->name('projects.processes.org-chart.generate');
    Route::post('/projects/{project}/processes/org-chart/generate-holding', [ProcessController::class, 'generateHoldingOrgChart'])->middleware('role:admin,collaborator')->name('projects.processes.org-chart.generate-holding');
    Route::post('/projects/{project}/processes/org-chart/{orgChart}/retry-redrawn', [ProcessController::class, 'retryRedrawnOrgChart'])->middleware('role:admin,collaborator')->name('projects.processes.org-chart.retry-redrawn');
    Route::delete('/projects/{project}/processes/org-chart/{orgChart}', [ProcessController::class, 'deleteOrgChart'])->middleware('role:admin,collaborator')->name('projects.processes.org-chart.delete');
    Route::get('/projects/{project}/processes/org-chart/{orgChart}/preview', [ProcessController::class, 'previewOrgChart'])->middleware('role:admin,collaborator,client')->name('projects.processes.org-chart.preview');
    Route::get('/projects/{project}/processes/org-chart/{orgChart}/redrawn-preview', [ProcessController::class, 'previewRedrawnOrgChart'])->middleware('role:admin,collaborator,client')->name('projects.processes.org-chart.preview-redrawn');
    Route::get('/projects/{project}/processes/org-chart/{orgChart}/export-pdf', [ProcessController::class, 'exportGeneratedOrgChartPdf'])->middleware('role:admin,collaborator,client')->name('projects.processes.org-chart.export-pdf');
    Route::get('/projects/{project}/processes/org-chart/{orgChart}/export-xlsx', [ProcessController::class, 'exportGeneratedOrgChartXlsx'])->middleware('role:admin,collaborator,client')->name('projects.processes.org-chart.export-xlsx');
    Route::patch('/projects/{project}/processes/org-chart/{orgChart}/redrawn', [ProcessController::class, 'updateRedrawnOrgChart'])->middleware('role:admin,collaborator')->name('projects.processes.org-chart.redrawn.update');
    Route::post('/projects/{project}/processes/operators', [ProcessController::class, 'storeOperator'])->middleware('role:admin,collaborator')->name('projects.processes.operators.store');
    Route::patch('/projects/{project}/processes/operators/{operator}', [ProcessController::class, 'updateOperator'])->middleware('role:admin,collaborator')->name('projects.processes.operators.update');
    Route::delete('/projects/{project}/processes/operators/{operator}', [ProcessController::class, 'deleteOperator'])->middleware('role:admin,collaborator')->name('projects.processes.operators.delete');
    Route::post('/projects/{project}/processes/org-chart/suggest-owner', [ProcessController::class, 'suggestOwnerFromOrgChart'])->middleware('role:admin,collaborator')->name('projects.processes.org-chart.suggest-owner');
    Route::post('/projects/{project}/processes/assist', [ProcessController::class, 'assistCompilation'])->middleware('role:admin,collaborator')->name('projects.processes.assist');
    Route::get('/projects/{project}/processes/export-word', [ProcessController::class, 'exportWord'])->middleware('role:admin,collaborator,client')->name('projects.processes.export-word');
    Route::get('/projects/{project}/processes/export-pdf', [ProcessController::class, 'exportPdf'])->middleware('role:admin,collaborator,client')->name('projects.processes.export-pdf');
    Route::get('/projects/{project}/processes/validation-export/pdf', [ProcessController::class, 'exportValidationPdf'])->middleware('role:admin,collaborator,client')->name('projects.processes.validation-export.pdf');
    Route::get('/projects/{project}/processes/validation-export/word', [ProcessController::class, 'exportValidationWord'])->middleware('role:admin,collaborator,client')->name('projects.processes.validation-export.word');
    Route::get('/projects/{project}/processes/validation-export/bundle', [ProcessController::class, 'exportValidationBundle'])->middleware('role:admin,collaborator,client')->name('projects.processes.validation-export.bundle');
    Route::get('/projects/{project}/interventions', [InterventionController::class, 'index'])->middleware('role:admin,collaborator,client')->name('projects.interventions.index');
    Route::post('/projects/{project}/interventions/generate', [InterventionController::class, 'generate'])->middleware('role:admin,collaborator')->name('projects.interventions.generate');
    Route::post('/projects/{project}/interventions/import-master', [InterventionController::class, 'importMaster'])->middleware('role:admin,collaborator')->name('projects.interventions.import-master');
    Route::post('/projects/{project}/interventions', [InterventionController::class, 'store'])->middleware('role:admin,collaborator')->name('projects.interventions.store');
    Route::patch('/projects/{project}/interventions/{intervention}', [InterventionController::class, 'update'])->middleware('role:admin,collaborator')->name('projects.interventions.update');
    Route::delete('/projects/{project}/interventions/{intervention}', [InterventionController::class, 'destroy'])->middleware('role:admin,collaborator')->name('projects.interventions.destroy');
    Route::post('/projects/{project}/interventions/reorder', [InterventionController::class, 'reorder'])->middleware('role:admin,collaborator')->name('projects.interventions.reorder');
    Route::post('/projects/{project}/interventions/export-pdf', [InterventionController::class, 'exportPdf'])->middleware('role:admin,collaborator,client')->name('projects.interventions.export-pdf');
    Route::get('/projects/{project}/compliance', [ComplianceController::class, 'index'])->middleware('role:admin,collaborator,client')->name('projects.compliance.index');
    Route::post('/projects/{project}/compliance', [ComplianceController::class, 'store'])->middleware('role:admin,collaborator')->name('projects.compliance.store');
    Route::post('/projects/{project}/compliance/auto-ingest-visura', [ComplianceController::class, 'autoIngestFromDrive'])->middleware('role:admin,collaborator')->name('projects.compliance.auto-ingest-visura');
});

require __DIR__.'/auth.php';
