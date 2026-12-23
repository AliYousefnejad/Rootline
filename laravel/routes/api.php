<?php

use App\Http\Controllers\DeploymentController;
use App\Http\Controllers\IngestController;
use Illuminate\Support\Facades\Route;

Route::post('/ingest/{source}/{project}', IngestController::class);
Route::post('/projects/{project}/deployments', DeploymentController::class);
