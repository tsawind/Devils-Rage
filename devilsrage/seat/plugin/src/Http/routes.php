<?php

declare(strict_types=1);

use DevilsRage\Seat\Http\Controllers\AccountsController;
use DevilsRage\Seat\Http\Controllers\AppApiController;
use DevilsRage\Seat\Http\Controllers\BotApiController;
use DevilsRage\Seat\Http\Controllers\HomeController;
use DevilsRage\Seat\Http\Controllers\LaunchGroupsController;
use DevilsRage\Seat\Http\Controllers\PiController;
use DevilsRage\Seat\Http\Controllers\PiSuggestController;
use DevilsRage\Seat\Http\Controllers\PlannerController;
use DevilsRage\Seat\Http\Controllers\RemindersController;
use DevilsRage\Seat\Http\Controllers\SkillPlansController;
use DevilsRage\Seat\Http\Controllers\SpFarmController;
use DevilsRage\Seat\Http\Controllers\SrpBattleController;
use DevilsRage\Seat\Http\Controllers\SuggestionsController;
use DevilsRage\Seat\Http\Middleware\AppKeyAuth;
use DevilsRage\Seat\Http\Middleware\BotApiKey;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Route;

Route::group([
    'middleware' => ['web', 'auth', 'locale'],
    'prefix' => 'devilsrage',
], function (): void {
    Route::get('home', [HomeController::class, 'home'])->name('devilsrage.home');
    Route::get('stuff', [HomeController::class, 'stuff'])->name('devilsrage.stuff');
    Route::get('menu', [HomeController::class, 'menu'])->name('devilsrage.menu');
    Route::post('view-mode', [HomeController::class, 'viewMode'])->name('devilsrage.viewmode');
    Route::post('menu', [HomeController::class, 'saveMenu'])->name('devilsrage.menu.save');
    Route::get('accounts', [AccountsController::class, 'index'])->name('devilsrage.accounts.index');
    // Patch 49: log a character in from My accounts (and come back here).
    Route::get('accounts/login/{account?}', [AccountsController::class, 'login'])->name('devilsrage.accounts.login');
    Route::get('accounts/login-main', [AccountsController::class, 'loginMain'])->name('devilsrage.accounts.login-main');
    // Patch 49b: the app's Your accounts screen, and dragging accounts / characters into order.
    Route::get('your-accounts', [AccountsController::class, 'screen'])->name('devilsrage.your-accounts');
    Route::post('accounts/order', [AccountsController::class, 'orderAccounts'])->name('devilsrage.accounts.order');
    Route::post('accounts/{account}/characters/order', [AccountsController::class, 'orderCharacters'])->name('devilsrage.accounts.characters.order');
    // Patch 50: PI screen (the app's PI tab; works in a browser too) and its opt-in daily message.
    Route::get('pi', [PiController::class, 'screen'])->name('devilsrage.pi');
    // Patch 54: SRP for a whole fight (zKillboard / br.evetools related link, or kill links).
    Route::get('srp-battle', [SrpBattleController::class, 'index'])->middleware('can:srp.request')->name('devilsrage.srp.battle');
    Route::post('srp-battle', [SrpBattleController::class, 'file'])->middleware('can:srp.request')->name('devilsrage.srp.battle.file');
    Route::post('pi/alerts', [PiController::class, 'saveAlerts'])->name('devilsrage.pi.alerts');
    Route::post('pi/alerts/test', [PiController::class, 'testAlert'])->name('devilsrage.pi.alerts.test');
    Route::post('pi/update', [PiController::class, 'forceUpdate'])->name('devilsrage.pi.update');
    // Patch 71: the app's PI video scan (planets + anchors, save / read / delete a scan).
    Route::get('pi/scan-planets', [PiController::class, 'scanPlanets'])->name('devilsrage.pi.scan.planets');
    Route::get('pi/corp-map.json', [PiController::class, 'corpMapJson'])->name('devilsrage.pi.corpmap');
    Route::get('pi/history.json', [PiController::class, 'scanHistory'])->name('devilsrage.pi.history');
    Route::post('pi/scans', [PiController::class, 'saveScan'])->name('devilsrage.pi.scans.store');
    Route::get('pi/scans/{planet}/{resource}', [PiController::class, 'scanCells'])->whereNumber('planet')->name('devilsrage.pi.scans.show');
    Route::post('pi/scans/{planet}/{resource}/delete', [PiController::class, 'deleteScan'])->whereNumber('planet')->name('devilsrage.pi.scans.delete');
    // The planet scan (remake): each planet's shared sky and bare map.
    Route::get('pi/maps/{planet}/{kind}', [PiController::class, 'planetMap'])->whereNumber('planet')->name('devilsrage.pi.maps.show');
    Route::post('pi/maps', [PiController::class, 'savePlanetMap'])->name('devilsrage.pi.maps.store');
    Route::post('pi/maps/{planet}/{kind}/delete', [PiController::class, 'deletePlanetMap'])->whereNumber('planet')->name('devilsrage.pi.maps.delete');
    Route::post('pi/tax', [PiController::class, 'saveTax'])->name('devilsrage.pi.tax');
    // Patch 59: PI colony templates (kept and traded on the PI screen).
    // 1 Jan: templates drawn on the corp's scans.
    Route::get('pi/suggest', [PiSuggestController::class, 'planets'])->name('devilsrage.pi.suggest');
    Route::get('pi/suggest/{planet}', [PiSuggestController::class, 'options'])->whereNumber('planet')->name('devilsrage.pi.suggest.planet');
    Route::post('pi/suggest/{planet}/{p2}', [PiSuggestController::class, 'make'])->whereNumber('planet')->whereNumber('p2')->name('devilsrage.pi.suggest.make');
    Route::post('pi/templates', [PiController::class, 'saveTemplate'])->name('devilsrage.pi.templates.store');
    Route::post('pi/templates/{template}', [PiController::class, 'updateTemplate'])->whereNumber('template')->name('devilsrage.pi.templates.update');
    Route::post('pi/templates/{template}/delete', [PiController::class, 'deleteTemplate'])->whereNumber('template')->name('devilsrage.pi.templates.delete');
    Route::post('accounts', [AccountsController::class, 'storeAccount'])->name('devilsrage.accounts.store');
    Route::get('accounts/mine.json', [\DevilsRage\Seat\Http\Controllers\LauncherAccountsController::class, 'mine'])->name('devilsrage.accounts.mine');
    Route::post('accounts/launcher-import', [\DevilsRage\Seat\Http\Controllers\LauncherAccountsController::class, 'import'])->name('devilsrage.accounts.launcher');
    Route::post('accounts/launcher-groups', [\DevilsRage\Seat\Http\Controllers\LauncherAccountsController::class, 'launcherGroups'])->name('devilsrage.accounts.launcher-groups');
    Route::post('accounts/launcher-status', [\DevilsRage\Seat\Http\Controllers\LauncherAccountsController::class, 'launcherStatus'])->name('devilsrage.accounts.launcher-status');
    Route::post('accounts/launcher-ids', [\DevilsRage\Seat\Http\Controllers\LauncherAccountsController::class, 'launcherIds'])->name('devilsrage.accounts.launcher-ids');
    Route::post('accounts/share', [AccountsController::class, 'share'])->name('devilsrage.accounts.share');
    Route::post('accounts/name', [AccountsController::class, 'saveName'])->name('devilsrage.accounts.name');
    Route::post('accounts/{account}/rename', [AccountsController::class, 'renameAccount'])->name('devilsrage.accounts.rename');
    Route::post('accounts/{account}/delete', [AccountsController::class, 'deleteAccount'])->name('devilsrage.accounts.delete');
    Route::post('accounts/{account}/login-groups', [AccountsController::class, 'setLoginGroups'])->name('devilsrage.accounts.logingroups');
    Route::post('accounts/{account}/characters', [AccountsController::class, 'addCharacter'])->name('devilsrage.accounts.characters.add');
    Route::post('accounts/{account}/external', [AccountsController::class, 'addExternal'])->name('devilsrage.accounts.characters.external');
    Route::post('account-characters/{accountCharacter}/fits', [AccountsController::class, 'setExternalFits'])->name('devilsrage.accounts.characters.fits');
    Route::post('account-characters/{accountCharacter}/groups', [AccountsController::class, 'setGroups'])->name('devilsrage.accounts.characters.groups');
    Route::post('account-characters/{accountCharacter}/access', [AccountsController::class, 'setAccess'])->name('devilsrage.accounts.characters.access');
    Route::get('account-characters/{accountCharacter}/login', [AccountsController::class, 'loginAccess'])->name('devilsrage.accounts.login-access');
    Route::post('account-characters/{accountCharacter}/corp-group', [AccountsController::class, 'setCorpGroup'])->name('devilsrage.accounts.characters.corpgroup');
    Route::post('accounts/{account}/omega', [AccountsController::class, 'setOmega'])->name('devilsrage.accounts.omega');
    Route::post('account-characters/{accountCharacter}/move', [AccountsController::class, 'moveCharacter'])->name('devilsrage.accounts.characters.move');
    Route::post('account-characters/{accountCharacter}/remove', [AccountsController::class, 'removeCharacter'])->name('devilsrage.accounts.characters.remove');

    Route::post('launch-groups', [AccountsController::class, 'storeGroup'])->name('devilsrage.groups.store');
    Route::post('launch-groups/{launchGroup}/delete', [AccountsController::class, 'deleteGroup'])->name('devilsrage.groups.delete');
    // Patch 66: launch groups for the desktop app, importing a PC's groups, corp groups from directors.
    Route::get('launch-groups.json', [LaunchGroupsController::class, 'json'])->name('devilsrage.groups.json');
    Route::get('assets.json', [\DevilsRage\Seat\Http\Controllers\AssetsController::class, 'json'])->name('devilsrage.assets.json');
    Route::post('assets/mode', [\DevilsRage\Seat\Http\Controllers\AssetsController::class, 'mode'])->name('devilsrage.assets.mode');
    Route::post('assets/watch', [\DevilsRage\Seat\Http\Controllers\AssetsController::class, 'watch'])->name('devilsrage.assets.watch');
    Route::post('assets/waypoint', [\DevilsRage\Seat\Http\Controllers\AssetsController::class, 'waypoint'])->name('devilsrage.assets.waypoint');
    Route::post('launch-groups/import', [LaunchGroupsController::class, 'import'])->name('devilsrage.groups.import');
    Route::post('launch-groups/app', [LaunchGroupsController::class, 'appSave'])->name('devilsrage.groups.app.save');
    Route::post('launch-groups/{launchGroup}/app-delete', [LaunchGroupsController::class, 'appDelete'])->name('devilsrage.groups.app.delete');
    Route::post('launch-groups/{launchGroup}/app-rename', [LaunchGroupsController::class, 'appRename'])->name('devilsrage.groups.app.rename');
    Route::post('launch-groups/corp', [LaunchGroupsController::class, 'storeCorp'])->name('devilsrage.groups.corp.store');
    // 7 Dec: the Devils app's own keys (made by the app while signed in; revocable).
    Route::post('app-keys', [AppApiController::class, 'makeKey'])->name('devilsrage.appkeys.make');
    Route::get('app-keys', [AppApiController::class, 'keys'])->name('devilsrage.appkeys.index');
    Route::post('app-keys/{appKey}/revoke', [AppApiController::class, 'revokeKey'])->whereNumber('appKey')->name('devilsrage.appkeys.revoke');
    Route::post('launch-groups/{launchGroup}/corp-delete', [LaunchGroupsController::class, 'deleteCorp'])->name('devilsrage.groups.corp.delete');

    Route::get('layout', [AccountsController::class, 'layout'])->name('devilsrage.layout');
    Route::get('planner', [PlannerController::class, 'index'])->name('devilsrage.planner');

    Route::get('sp-farm', [SpFarmController::class, 'index'])->name('devilsrage.spfarm.index');
    Route::post('sp-farm', [SpFarmController::class, 'store'])->name('devilsrage.spfarm.store');
    Route::post('sp-farm/trader', [SpFarmController::class, 'trader'])->name('devilsrage.spfarm.trader');
    Route::post('sp-farm/settings', [SpFarmController::class, 'settings'])->name('devilsrage.spfarm.settings');
    Route::post('sp-farm/{characterId}/delete', [SpFarmController::class, 'destroy'])->whereNumber('characterId')->name('devilsrage.spfarm.delete');

    Route::get('fleet-readiness', [\DevilsRage\Seat\Http\Controllers\FleetReadyController::class, 'index'])->name('devilsrage.readiness');
    // 31 Dec: the Fleet planner: several fleets, the corp's and your own.
    Route::post('fleets', [\DevilsRage\Seat\Http\Controllers\FleetReadyController::class, 'store'])->name('devilsrage.fleets.store');
    Route::post('fleets/skill-plan', [\DevilsRage\Seat\Http\Controllers\FleetReadyController::class, 'skillPlan'])->name('devilsrage.fleets.skillplan');
    Route::get('fleets/{fleet}', [\DevilsRage\Seat\Http\Controllers\FleetReadyController::class, 'show'])->whereNumber('fleet')->name('devilsrage.fleets.show');
    Route::post('fleets/{fleet}', [\DevilsRage\Seat\Http\Controllers\FleetReadyController::class, 'update'])->whereNumber('fleet')->name('devilsrage.fleets.update');
    Route::post('fleets/{fleet}/delete', [\DevilsRage\Seat\Http\Controllers\FleetReadyController::class, 'destroy'])->whereNumber('fleet')->name('devilsrage.fleets.delete');
    Route::get('skill-plans', [SkillPlansController::class, 'index'])->name('devilsrage.skillplans.index');
    Route::post('skill-plans', [SkillPlansController::class, 'store'])->name('devilsrage.skillplans.store');
    Route::get('skill-plans/{plan}', [SkillPlansController::class, 'show'])->name('devilsrage.skillplans.show');
    Route::post('skill-plans/{plan}/delete', [SkillPlansController::class, 'destroy'])->name('devilsrage.skillplans.delete');

    // Patch 39: suggestions board and one-time reminders.
    Route::get('suggestions', [SuggestionsController::class, 'index'])->name('devilsrage.suggestions.index');
    Route::post('suggestions', [SuggestionsController::class, 'store'])->name('devilsrage.suggestions.store');
    Route::post('suggestions/{suggestion}/vote', [SuggestionsController::class, 'vote'])->name('devilsrage.suggestions.vote');
    Route::post('suggestions/{suggestion}/comment', [SuggestionsController::class, 'comment'])->name('devilsrage.suggestions.comment');
    Route::post('suggestions/{suggestion}/status', [SuggestionsController::class, 'status'])->name('devilsrage.suggestions.status');
    Route::post('suggestions/{suggestion}/delete', [SuggestionsController::class, 'destroy'])->name('devilsrage.suggestions.delete');
    Route::get('reminders', [RemindersController::class, 'index'])->name('devilsrage.reminders.index');
    Route::post('reminders', [RemindersController::class, 'send'])->name('devilsrage.reminders.send');
});

// Read-only API for the mapper's Discord bot (key in X-DR-Key; see BotApiKey).
Route::group([
    'middleware' => [BotApiKey::class, ThrottleRequests::class.':240,1'],
    'prefix' => 'devilsrage/api',
], function (): void {
    Route::get('discord/{discordId}/jump-ships', [BotApiController::class, 'jumpShips']);
    Route::get('discord/{discordId}/assets', [BotApiController::class, 'assets']);
    Route::get('discord/{discordId}/can-fly/{fittingId}', [BotApiController::class, 'canFly'])->whereNumber('fittingId');
    Route::get('discord/{discordId}/accounts', [BotApiController::class, 'accounts']);
    Route::get('discord/{discordId}/extract', [BotApiController::class, 'extract']);
    Route::get('discord/{discordId}/fuel', [BotApiController::class, 'fuel']);
    Route::get('discord/{discordId}/health', [BotApiController::class, 'health']);
    Route::get('people', [BotApiController::class, 'people']);
    Route::get('ship-fit/{characterId}/{shipTypeId}', [BotApiController::class, 'shipFit'])->whereNumber(['characterId', 'shipTypeId']);
    Route::get('fits', [BotApiController::class, 'fits']);
    Route::get('fits/{fittingId}', [BotApiController::class, 'fit'])->whereNumber('fittingId');
});

// 7 Dec: the Devils app's API, with its own key ("Authorization: Bearer drk_..."; AppKeyAuth).
Route::group([
    'middleware' => [AppKeyAuth::class, ThrottleRequests::class.':600,1', \Illuminate\Routing\Middleware\SubstituteBindings::class],
    'prefix' => 'devilsrage/app',
], function (): void {
    Route::get('me', [AppApiController::class, 'me']);
    Route::get('launch-groups.json', [LaunchGroupsController::class, 'json']);
    Route::post('launch-groups', [LaunchGroupsController::class, 'appSave']);
    Route::post('launch-groups/{launchGroup}/delete', [LaunchGroupsController::class, 'appDelete'])->whereNumber('launchGroup');
    Route::post('launch-groups/{launchGroup}/rename', [LaunchGroupsController::class, 'appRename'])->whereNumber('launchGroup');
    Route::post('accounts-info', [AppApiController::class, 'accountsInfo']);
    // Assets (the app's Assets page, kept on the PC and refreshed with the key).
    Route::get('assets.json', [\DevilsRage\Seat\Http\Controllers\AssetsController::class, 'json']);
    Route::post('assets/mode', [\DevilsRage\Seat\Http\Controllers\AssetsController::class, 'mode']);
    Route::post('assets/watch', [\DevilsRage\Seat\Http\Controllers\AssetsController::class, 'watch']);
    Route::post('assets/waypoint', [\DevilsRage\Seat\Http\Controllers\AssetsController::class, 'waypoint']);
    Route::get('files', [AppApiController::class, 'files']);
    Route::post('files', [AppApiController::class, 'startFile']);
    Route::post('files/{appFile}/chunk/{index}', [AppApiController::class, 'putChunk'])->whereNumber('appFile')->whereNumber('index');
    Route::post('files/{appFile}/done', [AppApiController::class, 'finishFile'])->whereNumber('appFile');
    Route::get('files/{appFile}/chunk/{index}', [AppApiController::class, 'getChunk'])->whereNumber('appFile')->whereNumber('index');
    Route::post('files/{appFile}/share', [AppApiController::class, 'shareFile'])->whereNumber('appFile');
    Route::post('files/{appFile}/delete', [AppApiController::class, 'deleteFile'])->whereNumber('appFile');
});
