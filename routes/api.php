<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use NavinPrakash\LaravelWorkflow\Http\Controllers\InstanceController;
use NavinPrakash\LaravelWorkflow\Http\Controllers\RoleController;
use NavinPrakash\LaravelWorkflow\Http\Controllers\TaskController;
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
Route::get('versions/{version}/layout', [VersionController::class, 'layout'])->name('versions.layout');
Route::put('versions/{version}/layout', [VersionController::class, 'saveLayout'])->name('versions.layout.save');
Route::get('roles', [RoleController::class, 'index'])->name('roles.index');

// Runtime API (ADR-078).

Route::get('tasks', [TaskController::class, 'index'])->name('tasks.index');

Route::post('workflows/{key}/instances', [InstanceController::class, 'start'])->name('instances.start');
Route::get('instances', [InstanceController::class, 'index'])->name('instances.index');
Route::get('instances/{instance}', [InstanceController::class, 'show'])->name('instances.show');
Route::get('instances/{instance}/history', [InstanceController::class, 'history'])->name('instances.history');
Route::post('instances/{instance}/complete', [InstanceController::class, 'complete'])->name('instances.complete');
Route::post('instances/{instance}/return', [InstanceController::class, 'returnTask'])->name('instances.return');
Route::post('instances/{instance}/resubmit', [InstanceController::class, 'resubmit'])->name('instances.resubmit');
Route::post('instances/{instance}/cancel', [InstanceController::class, 'cancel'])->name('instances.cancel');
Route::post('instances/{instance}/reassign', [InstanceController::class, 'reassign'])->name('instances.reassign');
Route::post('instances/{instance}/assignees', [InstanceController::class, 'addAssignee'])->name('instances.assignees.store');
Route::post('instances/{instance}/delegate', [InstanceController::class, 'delegate'])->name('instances.delegate');
Route::post('instances/{instance}/take-back', [InstanceController::class, 'takeBack'])->name('instances.take_back');
