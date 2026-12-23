<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use NavinPrakash\LaravelWorkflow\Http\Controllers\Web\InstanceFormController;

// Form routes behind the Blade components (ADR-085). The service provider
// adds the configured prefix, middleware and the "laravel-workflow-web."
// name prefix.

Route::post('instances/{instance}/complete', [InstanceFormController::class, 'complete'])->name('instances.complete');
Route::post('instances/{instance}/return', [InstanceFormController::class, 'returnTask'])->name('instances.return');
Route::post('instances/{instance}/resubmit', [InstanceFormController::class, 'resubmit'])->name('instances.resubmit');
Route::post('instances/{instance}/cancel', [InstanceFormController::class, 'cancel'])->name('instances.cancel');
