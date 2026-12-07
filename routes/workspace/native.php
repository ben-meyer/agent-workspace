<?php

use App\Http\Controllers\Native\AgentBuilderController;
use App\Http\Controllers\Native\BudgetRaiseController;
use App\Http\Controllers\Native\InboxController;
use App\Http\Controllers\Native\McpServerController;
use Illuminate\Support\Facades\Route;

// Native agents & governance slice: "Needs you" inbox, native agent builder, MCP server registry.

Route::get('inbox', [InboxController::class, 'index'])->name('inbox.index');
Route::post('approvals/{approval}/decide', [InboxController::class, 'decide'])->whereNumber('approval')->name('approvals.decide');

Route::get('agents/create', [AgentBuilderController::class, 'create'])->name('agents.builder.create');
Route::post('agents', [AgentBuilderController::class, 'store'])->name('agents.builder.store');
Route::get('agents/{agent}/edit', [AgentBuilderController::class, 'edit'])->whereNumber('agent')->name('agents.builder.edit');
Route::put('agents/{agent}/native', [AgentBuilderController::class, 'update'])->whereNumber('agent')->name('agents.builder.update');
Route::post('agents/{agent}/budget-raise', [BudgetRaiseController::class, 'store'])->whereNumber('agent')->name('agents.budget-raise');

Route::get('tools', [McpServerController::class, 'index'])->name('tools.index');
Route::post('tools/servers', [McpServerController::class, 'store'])->name('tools.servers.store');
Route::patch('tools/servers/{server}', [McpServerController::class, 'update'])->whereNumber('server')->name('tools.servers.update');
Route::delete('tools/servers/{server}', [McpServerController::class, 'destroy'])->whereNumber('server')->name('tools.servers.destroy');
Route::post('tools/servers/{server}/sync', [McpServerController::class, 'sync'])->whereNumber('server')->name('tools.servers.sync');
Route::post('tools/servers/{server}/review', [McpServerController::class, 'review'])->whereNumber('server')->name('tools.servers.review');
Route::post('tools/servers/{server}/tools/{tool}/review', [McpServerController::class, 'review'])->whereNumber(['server', 'tool'])->name('tools.tools.review');
