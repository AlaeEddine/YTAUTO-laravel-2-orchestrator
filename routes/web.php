<?php

use App\Http\Controllers\AudioAssetController;
use App\Http\Controllers\L6RecommendationsController;
use App\Livewire\Dashboard;
use App\Livewire\Editorial\EditorialConfigForm;
use App\Livewire\Editorial\EditorialConfigsList;
use App\Livewire\History\PipelineHistory;
use App\Livewire\Llm\LlmProviderForm;
use App\Livewire\Llm\LlmProvidersList;
use App\Livewire\Runs\RunDetail;
use App\Livewire\Runs\RunsList;
use App\Livewire\Settings\ProcessingSettingsForm;
use Illuminate\Support\Facades\Route;

Route::get('/', Dashboard::class)->name('dashboard');

Route::get('/runs', RunsList::class)->name('runs.index');
Route::get('/runs/{run}', RunDetail::class)->name('runs.show');

Route::get('/editorial-configs', EditorialConfigsList::class)->name('editorial.index');
Route::get('/editorial-configs/{id?}', EditorialConfigForm::class)->name('editorial.form');

Route::get('/llm-providers', LlmProvidersList::class)->name('llm.index');
Route::get('/llm-providers/{id?}', LlmProviderForm::class)->name('llm.form');

Route::get('/settings', ProcessingSettingsForm::class)->name('settings');

Route::get('/history', PipelineHistory::class)->name('history');

// Lecture seule : etat du consommateur L6, decisions et tracabilite.
Route::get('/l6-recommendations', [L6RecommendationsController::class, 'index'])
    ->name('l6.recommendations');

// Streams narration assets (audio) from the private storage disk so they can
// be previewed with an inline <audio> player on the run detail page.
Route::get('/assets/{asset}', [AudioAssetController::class, 'stream'])
    ->name('assets.stream');
