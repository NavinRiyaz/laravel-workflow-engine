<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use NavinPrakash\LaravelWorkflow\Http\Controllers\VersionController;
use NavinPrakash\LaravelWorkflow\Http\Controllers\WorkflowController;

// Designer API (ADR-077). The service provider adds the configured prefix,
// middleware and the "laravel-workflow." name prefix.

Route::get('workflows', [WorkflowController::class, 'index'])->name('workflows.index');
Route::post('workflows', [WorkflowController::class, 'store'])->name('workflows.store');
Route::get('workflows/{key}/versions', [WorkflowController::class, 'versions'])->name('workflows.versions');
Route::post('workflows/{key}/versions', [WorkflowController::class, 'createDraft'])->name('workflows.drafts.store');

Route::get('versions/{version}', [VersionController::class, 'show'])->name('versions.show');
Route::put('versions/{version}/graph', [VersionController::class, 'saveGraph'])->name('versions.graph');
Route::post('versions/{version}/validate', [VersionController::class, 'validate'])->name('versions.validate');
Route::post('versions/{version}/publish', [VersionController::class, 'publish'])->name('versions.publish');
