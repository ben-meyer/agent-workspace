<?php

use App\Http\Controllers\Agents\AgentProfileController;
use App\Http\Controllers\Agents\ConnectionController;
use App\Http\Controllers\Agents\OrgChartController;
use App\Http\Controllers\Agents\PersonalAgentController;
use Illuminate\Support\Facades\Route;

// Agents UI slice: org chart, profile, external-agent connection, personal agents.
// GET /agents/create, POST /agents and GET /agents/{agent}/edit belong to the native agent builder.

Route::get('/agents', [OrgChartController::class, 'index'])->name('agents.index');
Route::post('/agents/external', [OrgChartController::class, 'storeExternal'])->name('agents.external.store');

Route::prefix('agents/{agent}')->whereNumber('agent')->group(function () {
    Route::get('/', [AgentProfileController::class, 'show'])->name('agents.show');
    Route::patch('/', [AgentProfileController::class, 'update'])->name('agents.update');
    Route::delete('/', [AgentProfileController::class, 'destroy'])->name('agents.destroy');
    Route::patch('/manager', [OrgChartController::class, 'reassign'])->name('agents.manager');
    Route::post('/resume', [OrgChartController::class, 'resume'])->name('agents.resume');
    Route::post('/revoke-tokens', [AgentProfileController::class, 'revokeTokens'])->name('agents.revoke-tokens');

    Route::get('/connection', [ConnectionController::class, 'show'])->name('agents.connection');
    Route::post('/tokens', [ConnectionController::class, 'issue'])->name('agents.tokens.issue');
    Route::post('/tokens/{token}/rotate', [ConnectionController::class, 'rotate'])->whereNumber('token')->name('agents.tokens.rotate');
    Route::delete('/tokens/{token}', [ConnectionController::class, 'revoke'])->whereNumber('token')->name('agents.tokens.revoke');
});

Route::get('/settings/personal-agents', [PersonalAgentController::class, 'index'])->name('personal-agents.index');
Route::post('/settings/personal-agents', [PersonalAgentController::class, 'store'])->name('personal-agents.store');
