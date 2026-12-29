<?php

use App\Http\Controllers\AgentController;
use App\Http\Controllers\AgentVkGroupCheckController;
use App\Http\Controllers\AgentOkController;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\ChannelGroupController;
use App\Http\Controllers\ChangelogController;
use App\Http\Controllers\MessageStatisticsController;
use App\Http\Controllers\MiscController;
use App\Http\Controllers\OfferAdminController;
use App\Http\Controllers\OfferController;
use App\Http\Controllers\PostingChannelController;
use App\Http\Controllers\StatController;
use App\Http\Middleware\AdminAuthMiddleware;
use App\Http\Middleware\ApiKeyMiddleware;
use App\Http\Middleware\HandleOkCallbackOnHome;
use App\Http\Middleware\MonitorWebhook;
use Illuminate\Support\Facades\Route;

Route::post('/offer', [OfferController::class, 'offer'])->middleware([MonitorWebhook::class, ApiKeyMiddleware::class]);
Route::get('/api/get-stats', [StatController::class, 'getStats'])->middleware(ApiKeyMiddleware::class);

Route::get('/login', [AuthController::class, 'loginForm'])->name('login.form');
Route::post('/login', [AuthController::class, 'login']);
Route::post('/logout', [AuthController::class, 'logout']);
Route::get('/_phpmyadmin_session', [AuthController::class, 'phpMyAdminSession']);

Route::middleware(AdminAuthMiddleware::class)->group(function () {
    $home = Route::get('/', [OfferController::class, 'index']);
    $okRedirectUri = (string) config('services.ok.redirect_uri');
    if ($okRedirectUri !== '' && in_array(parse_url($okRedirectUri, PHP_URL_PATH), [null, '/'], true)) {
        $home->middleware(HandleOkCallbackOnHome::class)->block(15, 15);
    }
    Route::get('/agents', [AgentController::class, 'list']);
    Route::get('/agents/{agent}/message-statistics', MessageStatisticsController::class)->whereNumber('agent');
    Route::get('/agents/create', [AgentController::class, 'create']);
    Route::post('/agents', [AgentController::class, 'store']);
    Route::get('/agents/edit/{id}', [AgentController::class, 'edit'])->name('agents.edit');
    Route::post('/agents/{agent}/ok/connect', [AgentOkController::class, 'start'])
        ->whereNumber('agent')->name('agents.ok.connect')->block(15, 15);
    Route::get('/agents/ok/callback', [AgentOkController::class, 'callback'])
        ->name('agents.ok.callback')->block(15, 15);
    Route::post('/agents/{agent}/posting/{channel}', [PostingChannelController::class, 'update'])
        ->whereNumber('agent')->name('agents.posting.update');
    Route::post('/offers/{offer}/channels/{channel}/retry', [PostingChannelController::class, 'retry'])
        ->whereNumber('offer')->name('offers.channels.retry');
    Route::get('/agents/{id}/friends', [AgentController::class, 'friends'])->whereNumber('id');
    Route::post('/agents/save/{id}', [AgentController::class, 'save']);
    Route::post('/agents/settings/{id}', [AgentController::class, 'updateSettings']);
    Route::post('/agents/settings/{id}/card', [AgentController::class, 'uploadWelcomeCard'])->whereNumber('id');
    Route::post('/agents/delete/{id}', [AgentController::class, 'delete']);
    Route::get('/agents/change-token/{id}', [AgentController::class, 'changeToken']);
    Route::post('/agents/update-token/{id}', [AgentController::class, 'updateToken']);
    Route::post('/agents/{agent}/vk-group-check', [AgentVkGroupCheckController::class, 'store'])->whereNumber('agent');
    Route::get('/agents/{agent}/vk-group-check/{check}', [AgentVkGroupCheckController::class, 'show'])
        ->whereNumber('agent')->whereUuid('check');
    Route::post('/agents/token-permissions/{id}', [AgentController::class, 'getTokenPermissions']);
    Route::get('/offers', [OfferAdminController::class, 'index'])->name('offers.index');
    Route::get('/offers/{offer}/tasks', [OfferAdminController::class, 'tasks'])->whereNumber('offer')->name('offers.tasks');
    Route::get('/offers/{offer}/status', [OfferAdminController::class, 'status'])->whereNumber('offer')->name('offers.status');
    Route::post('/offers/{offer}/retry', [OfferAdminController::class, 'retry'])->whereNumber('offer')->name('offers.retry');
    Route::get('/misc', [MiscController::class, 'legacy'])->name('misc');
    Route::get('/settings/{section}', [MiscController::class, 'index'])
        ->whereIn('section', array_keys(config('admin-settings')))->name('settings.section');
    Route::put('/misc/video', [MiscController::class, 'updateVideo'])->name('misc.video.update');
    Route::post('/misc/groups', [ChannelGroupController::class, 'store'])->name('misc.groups.store');
    Route::put('/misc/groups/{group}', [ChannelGroupController::class, 'update'])->whereNumber('group')->name('misc.groups.update');
    Route::delete('/misc/groups/{group}', [ChannelGroupController::class, 'destroy'])->whereNumber('group')->name('misc.groups.destroy');
    Route::put('/misc/texts/{key}', [MiscController::class, 'updateText'])->name('misc.texts.update');
    Route::post('/misc/comments', [MiscController::class, 'storeComment'])->name('misc.comments.store');
    Route::put('/misc/comments/{id}', [MiscController::class, 'updateComment'])->whereNumber('id')->name('misc.comments.update');
    Route::delete('/misc/comments/{id}', [MiscController::class, 'destroyComment'])->whereNumber('id')->name('misc.comments.destroy');
    Route::get('/changelog', [ChangelogController::class, 'index'])->name('changelog');
    Route::post('/changelog/seen', [ChangelogController::class, 'markSeen'])->name('changelog.seen');
});

