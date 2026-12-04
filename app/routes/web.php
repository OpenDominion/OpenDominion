<?php

use Illuminate\Routing\Router;
use Spatie\Honeypot\ProtectAgainstSpam;

/** @var Router $router */
$router->get('/')->uses('HomeController@getIndex')->name('home');
$router->get('user-agreement')->uses('HomeController@getUserAgreement')->name('user-agreement');
$router->get('about')->uses('HomeController@getAboutPage')->name('about');
$router->get('terms')->uses('HomeController@getTermsPage')->name('terms');
$router->get('privacy')->uses('HomeController@getPrivacyPage')->name('privacy');
$router->get('api-docs')->uses('HomeController@getApiDocsPage')->name('api-docs');
$router->get('hall-of-fame')->uses('HomeController@getHallOfFame')->name('hall-of-fame');
$router->get('round/calendar')->uses('RoundController@getCalendar')->name('round.calendar');

// Authentication

$router->group(['prefix' => 'auth', 'as' => 'auth.'], static function (Router $router) {

    $router->group(['middleware' => 'guest'], static function (Router $router) {

        // Authentication
        $router->get('login')->uses('Auth\LoginController@showLoginForm')->name('login');
        $router->post('login')->uses('Auth\LoginController@login');

        // Registration
        $router->get('register')->uses('Auth\RegisterController@showRegistrationForm')->name('register');
        $router->post('register')->uses('Auth\RegisterController@register')->middleware(ProtectAgainstSpam::class);
        $router->get('activate/{activation_code}')->uses('Auth\RegisterController@activate')->name('activate');

        // Password Reset
        $router->get('password/reset', 'Auth\ForgotPasswordController@showLinkRequestForm')->name('password.request');
        $router->post('password/email', 'Auth\ForgotPasswordController@sendResetLinkEmail')->name('password.email');
        $router->get('password/reset/{token}', 'Auth\ResetPasswordController@showResetForm')->name('password.reset');
        $router->post('password/reset', 'Auth\ResetPasswordController@reset');

    });

    $router->group(['middleware' => 'auth'], static function (Router $router) {

        // Logout
        $router->post('logout')->uses('Auth\LoginController@logout')->name('logout');

    });

});

// Gameplay

$router->group(['middleware' => 'auth'], static function (Router $router) {

    $router->get('discord/unlink')->uses('Auth\DiscordConnectController@discordUnlink')->name('discord-unlink');
    $router->get('discord/link')->uses('Auth\DiscordConnectController@discordLinkCallback')->name('discord-link-callback');
    $router->get('discord/join')->uses('Auth\DiscordConnectController@discordJoinCallback')->name('discord-join-callback');

    // Dashboard
    $router->get('dashboard')->uses('DashboardController@getIndex')->name('dashboard');

    // Settings
    $router->get('settings')->uses('SettingsController@getIndex')->name('settings');
    $router->post('settings')->uses('SettingsController@postIndex');

    // Round Register
    $router->get('round/{round}/register')->uses('RoundController@getRegister')->name('round.register');
    $router->post('round/{round}/register')->uses('RoundController@postRegister');

    // Message Board
    $router->get('message-board')->uses('MessageBoardController@getIndex')->name('message-board');
    $router->get('message-board/avatar')->uses('MessageBoardController@getChangeAvatar')->name('message-board.avatar');
    $router->post('message-board/avatar')->uses('MessageBoardController@postChangeAvatar');
    $router->get('message-board/create')->uses('MessageBoardController@getCreate')->name('message-board.create');
    $router->post('message-board/create')->uses('MessageBoardController@postCreate');
    $router->get('message-board/thread/{thread}')->uses('MessageBoardController@getThread')->name('message-board.thread');
    $router->get('message-board/thread/{thread}/edit')->uses('MessageBoardController@getEditThread')->name('message-board.thread.edit');
    $router->post('message-board/thread/{thread}/edit')->uses('MessageBoardController@postEditThread');
    $router->post('message-board/thread/{thread}/reply')->uses('MessageBoardController@postReply')->name('message-board.reply');
    $router->get('message-board/thread/{thread}/delete')->uses('MessageBoardController@getDeleteThread')->name('message-board.delete.thread');
    $router->post('message-board/thread/{thread}/delete')->uses('MessageBoardController@postDeleteThread');
    $router->get('message-board/thread/{thread}/flag')->uses('MessageBoardController@getFlagThread')->name('message-board.flag.thread');
    $router->get('message-board/post/{post}/delete')->uses('MessageBoardController@getDeletePost')->name('message-board.delete.post');
    $router->post('message-board/post/{post}/delete')->uses('MessageBoardController@postDeletePost');
    $router->get('message-board/post/{post}/flag')->uses('MessageBoardController@getFlagPost')->name('message-board.flag.post');
    $router->get('message-board/{category}')->uses('MessageBoardController@getCategory')->name('message-board.category');

    $router->group(['prefix' => 'dominion', 'as' => 'dominion.'], static function (Router $router) {

        // Dominion Select
        $router->post('{dominion}/select')->uses('Dominion\SelectController@postSelect')->name('select');

        // Dominion
        $router->group(['middleware' => ['dominionselected', 'updatelastonline']], static function (Router $router) {

            $router->get('/')->uses('Dominion\IndexController@getIndex');

            // Status
            $router->get('status')->uses('Dominion\StatusController@getStatus')->name('status');

            // Advisors
            $router->get('advisors')->uses('Dominion\AdvisorsController@getAdvisors')->name('advisors');
            $router->get('advisors/op-center')->uses('Dominion\AdvisorsController@getAdvisorsOpCenter')->name('advisors.op-center');
            $router->get('advisors/production')->uses('Dominion\AdvisorsController@getAdvisorsProduction')->name('advisors.production');
            $router->get('advisors/military')->uses('Dominion\AdvisorsController@getAdvisorsMilitary')->name('advisors.military');
            $router->get('advisors/magic')->uses('Dominion\AdvisorsController@getAdvisorsMagic')->name('advisors.magic');
            $router->get('advisors/rankings')->uses('Dominion\AdvisorsController@getAdvisorsRankings')->name('advisors.rankings');
            $router->get('advisors/statistics')->uses('Dominion\AdvisorsController@getAdvisorsStatistics')->name('advisors.statistics');

            $router->get('realm/advisors/{target}/op-center')->uses('Dominion\AdvisorsController@getAdvisorsOpCenter')->name('realm.advisors.op-center');
            $router->get('realm/advisors/{target}/production')->uses('Dominion\AdvisorsController@getAdvisorsProduction')->name('realm.advisors.production');
            $router->get('realm/advisors/{target}/military')->uses('Dominion\AdvisorsController@getAdvisorsMilitary')->name('realm.advisors.military');
            $router->get('realm/advisors/{target}/magic')->uses('Dominion\AdvisorsController@getAdvisorsMagic')->name('realm.advisors.magic');
            $router->get('realm/advisors/{target}/rankings')->uses('Dominion\AdvisorsController@getAdvisorsRankings')->name('realm.advisors.rankings');
            $router->get('realm/advisors/{target}/statistics')->uses('Dominion\AdvisorsController@getAdvisorsStatistics')->name('realm.advisors.statistics');

            // Daily Bonus
            $router->get('bonuses')->uses('Dominion\DailyBonusesController@getBonuses')->name('bonuses');
            $router->post('bonuses/platinum')->uses('Dominion\DailyBonusesController@postBonusesPlatinum')->name('bonuses.platinum');
            $router->post('bonuses/land')->uses('Dominion\DailyBonusesController@postBonusesLand')->name('bonuses.land');
            $router->get('bonuses/automation')->uses('Dominion\DailyBonusesController@getAutomatedActions')->name('bonuses.actions');
            $router->post('bonuses/automation')->uses('Dominion\DailyBonusesController@postAutomatedActions');
            $router->post('bonuses/automation/delete')->uses('Dominion\DailyBonusesController@postDeleteAutomatedAction')->name('bonuses.actions.delete');
            $router->post('bonuses/automation/reorder')->uses('Dominion\DailyBonusesController@postReorderAutomatedAction')->name('bonuses.actions.reorder');
            $router->post('bonuses/automation/edit')->uses('Dominion\DailyBonusesController@postEditAutomatedAction')->name('bonuses.actions.edit');
            $router->post('bonuses/automation/duplicate')->uses('Dominion\DailyBonusesController@postDuplicateAutomatedAction')->name('bonuses.actions.duplicate');
            $router->post('bonuses/automation/copy-tick')->uses('Dominion\DailyBonusesController@postCopyAutomatedTick')->name('bonuses.actions.copy-tick');
            $router->post('bonuses/automation/templates')->uses('Dominion\DailyBonusesController@postAutomationTemplate')->name('bonuses.actions.templates');
            $router->post('bonuses/automation/clear')->uses('Dominion\DailyBonusesController@postClearAutomatedActions')->name('bonuses.actions.clear');

            // Exploration
            $router->get('explore')->uses('Dominion\ExplorationController@getExplore')->name('explore');
            $router->post('explore')->uses('Dominion\ExplorationController@postExplore');
            $router->post('explore/expedition')->uses('Dominion\ExplorationController@postExpedition')->name('explore.expedition');

            // Construction
            $router->get('construct')->uses('Dominion\ConstructionController@getConstruction')->name('construct');
            $router->post('construct')->uses('Dominion\ConstructionController@postConstruction');
            $router->get('destroy')->uses('Dominion\ConstructionController@getDestroy')->name('destroy');
            $router->post('destroy')->uses('Dominion\ConstructionController@postDestroy');

            // Rezoning
            $router->get('rezone')->uses('Dominion\RezoneController@getRezone')->name('rezone');
            $router->post('rezone')->uses('Dominion\RezoneController@postRezone');

            // Improvements
            $router->get('improvements')->uses('Dominion\ImprovementController@getImprovements')->name('improvements');
            $router->post('improvements')->uses('Dominion\ImprovementController@postImprovements');
            $router->post('improvements/resource')->uses('Dominion\ImprovementController@postPreferredResource')->name('improvements.resource');

            // National Bank
            $router->get('bank')->uses('Dominion\BankController@getBank')->name('bank');
            $router->post('bank')->uses('Dominion\BankController@postBank');

            // Techs
            $router->get('techs')->uses('Dominion\TechController@getTechs')->name('techs');
            $router->post('techs')->uses('Dominion\TechController@postTechs');
            $router->post('techs/temporary')->uses('Dominion\TechController@postTemporaryTech')->name('techs.temporary-tech');

            // Heroes
            $router->get('heroes')->uses('Dominion\HeroController@getHeroes')->name('heroes');
            $router->post('heroes')->uses('Dominion\HeroController@postHeroes');
            $router->post('heroes/create')->uses('Dominion\HeroController@postCreateHero')->name('heroes.create');
            $router->post('heroes/loadout')->uses('Dominion\HeroController@postLoadout')->name('heroes.loadout');
            $router->post('heroes/skills')->uses('Dominion\HeroController@postSkills')->name('heroes.skills');
            $router->get('heroes/class')->uses('Dominion\HeroController@getClass')->name('heroes.class');
            $router->post('heroes/class')->uses('Dominion\HeroController@postClass');
            $router->get('heroes/battles')->uses('Dominion\HeroController@getBattles')->name('heroes.battles');
            $router->post('heroes/battles')->uses('Dominion\HeroController@postBattles');
            $router->get('heroes/battles/action/delete')->uses('Dominion\HeroController@getDeleteCombatAction')->name('heroes.battles.action.delete');
            $router->post('heroes/battles/orders')->uses('Dominion\HeroController@postBattleOrders')->name('heroes.battles.orders');
            $router->get('heroes/battles/practice')->uses('Dominion\HeroController@getPracticeBattle')->name('heroes.battles.practice');
            $router->post('heroes/battles/practice')->uses('Dominion\HeroController@postPracticeBattle');
            $router->get('heroes/battles/queue')->uses('Dominion\HeroController@getJoinQueue')->name('heroes.battles.queue');
            $router->get('heroes/battles/dequeue')->uses('Dominion\HeroController@getLeaveQueue')->name('heroes.battles.dequeue');
            $router->get('heroes/battles/leaderboard')->uses('Dominion\HeroController@getLeaderboard')->name('heroes.battles.leaderboard');
            $router->get('heroes/battles/report/{battle}')->uses('Dominion\HeroController@getBattleReport')->name('heroes.battles.report');
            $router->get('heroes/tournaments')->uses('Dominion\HeroController@getTournaments')->name('heroes.tournaments');
            $router->get('heroes/tournaments/{tournament}/join')->uses('Dominion\HeroController@getJoinTournament')->name('heroes.tournaments.join');
            $router->get('heroes/tournaments/{tournament}/leave')->uses('Dominion\HeroController@getLeaveTournament')->name('heroes.tournaments.leave');

            // Raids
            $router->get('raids')->uses('Dominion\RaidController@getRaids')->name('raids');
            $router->get('raids/{raid}/story')->uses('Dominion\RaidController@getRaidStory')->name('raids.story');
            $router->get('raids/{raid}/leaderboard')->uses('Dominion\RaidController@getRaidLeaderboard')->name('raids.leaderboard');
            $router->get('raids/objective/{objective}')->uses('Dominion\RaidController@getRaidObjective')->name('raids.objective');
            $router->get('raids/objective/{objective}/leaderboard')->uses('Dominion\RaidController@getRaidObjectiveLeaderboard')->name('raids.objective.leaderboard');
            $router->post('raids/tactic/{tactic}')->uses('Dominion\RaidController@postRaidTactic')->name('raids.tactic');

            // Wonders
            $router->get('wonders')->uses('Dominion\WonderController@getWonders')->name('wonders');
            $router->post('wonders')->uses('Dominion\WonderController@postWonders');

            // Military
            $router->get('military')->uses('Dominion\MilitaryController@getMilitary')->name('military');
            $router->post('military/change-draft-rate')->uses('Dominion\MilitaryController@postChangeDraftRate')->name('military.change-draft-rate');
            $router->post('military/train')->uses('Dominion\MilitaryController@postTrain')->name('military.train');
            $router->get('military/release')->uses('Dominion\MilitaryController@getRelease')->name('military.release');
            $router->post('military/release')->uses('Dominion\MilitaryController@postRelease');

            // Invade
            $router->get('invade')->uses('Dominion\InvasionController@getInvade')->name('invade');
            $router->post('invade')->uses('Dominion\InvasionController@postInvade');

            // Event result
            $router->get('event/{uuid}')->uses('Dominion\EventController@index')->name('event');

            // Calculations
            $router->get('calculations')->uses('Dominion\CalculationsController@getGeneral')->name('calculations');
            $router->post('calculations')->uses('Dominion\CalculationsController@postGeneral');
            $router->get('calculations/military')->uses('Dominion\CalculationsController@getMilitary')->name('calculations.military');

            // Magic
            $router->get('magic')->uses('Dominion\MagicController@getMagic')->name('magic');
            $router->post('magic')->uses('Dominion\MagicController@postMagic');

            // Espionage
            $router->get('espionage')->uses('Dominion\EspionageController@getEspionage')->name('espionage');
            $router->post('espionage')->uses('Dominion\EspionageController@postEspionage');

            // Relics
            $router->get('relics')->uses('Dominion\RelicsController@getIndex')->name('relics');
            $router->get('relics/history')->uses('Dominion\RelicsController@getHistory')->name('relics.history');
            $router->post('relics/search')->uses('Dominion\RelicsController@postSearch')->name('relics.search');
            $router->post('relics/{relic}/sell')->uses('Dominion\RelicsController@postSell')->name('relics.sell');
            $router->post('relics/{relic}/salvage')->uses('Dominion\RelicsController@postSalvage')->name('relics.salvage');
            $router->post('relics/{relic}/list')->uses('Dominion\RelicsController@postList')->name('relics.list');
            $router->post('relics/{relic}/unlist')->uses('Dominion\RelicsController@postUnlist')->name('relics.unlist');
            $router->post('relics/{relic}/purchase')->uses('Dominion\RelicsController@postPurchase')->name('relics.purchase');
            $router->get('relics/{relic}/map')->uses('Dominion\RelicsController@getTreasureMap')->name('relics.map');
            $router->post('relics/{relic}/dig')->uses('Dominion\RelicsController@postDig')->name('relics.dig');

            // Black Guard
            $router->get('black-guard')->uses('Dominion\BlackGuardController@getBlackGuard')->name('black-guard');
            $router->post('black-guard/spell')->uses('Dominion\BlackGuardController@postCastSpell')->name('black-guard.spell');
            $router->post('black-guard/espionage')->uses('Dominion\BlackGuardController@postPerformEspionage')->name('black-guard.espionage');

            // Search
            $router->get('search')->uses('Dominion\SearchController@getSearch')->name('search');

            // Council
            $router->get('council')->uses('Dominion\CouncilController@getIndex')->name('council');
            $router->get('council/create')->uses('Dominion\CouncilController@getCreate')->name('council.create');
            $router->post('council/create')->uses('Dominion\CouncilController@postCreate');
            $router->get('council/{thread}')->uses('Dominion\CouncilController@getThread')->name('council.thread');
            $router->post('council/{thread}/reply')->uses('Dominion\CouncilController@postReply')->name('council.reply');
            $router->get('council/{thread}/delete')->uses('Dominion\CouncilController@getDeleteThread')->name('council.delete.thread');
            $router->post('council/{thread}/delete')->uses('Dominion\CouncilController@postDeleteThread');
            $router->get('council/post/{post}/delete')->uses('Dominion\CouncilController@getDeletePost')->name('council.delete.post');
            $router->post('council/post/{post}/delete')->uses('Dominion\CouncilController@postDeletePost');

            // Forum
            $router->get('forum')->uses('Dominion\ForumController@getIndex')->name('forum');
            $router->get('forum/create')->uses('Dominion\ForumController@getCreate')->name('forum.create');
            $router->post('forum/create')->uses('Dominion\ForumController@postCreate');
            $router->get('forum/{thread}')->uses('Dominion\ForumController@getThread')->name('forum.thread');
            $router->post('forum/{thread}/reply')->uses('Dominion\ForumController@postReply')->name('forum.reply');
            $router->get('forum/{thread}/delete')->uses('Dominion\ForumController@getDeleteThread')->name('forum.delete.thread');
            $router->post('forum/{thread}/delete')->uses('Dominion\ForumController@postDeleteThread');
            $router->get('forum/{thread}/flag')->uses('Dominion\ForumController@getFlagThread')->name('forum.flag.thread');
            $router->get('forum/post/{post}/delete')->uses('Dominion\ForumController@getDeletePost')->name('forum.delete.post');
            $router->post('forum/post/{post}/delete')->uses('Dominion\ForumController@postDeletePost');
            $router->get('forum/post/{post}/flag')->uses('Dominion\ForumController@getFlagPost')->name('forum.flag.post');

            // Op Center
            $router->get('op-center')->uses('Dominion\OpCenterController@getIndex')->name('op-center');
            //$router->get('op-center/clairvoyance/{realmNumber}')->uses('Dominion\OpCenterController@getClairvoyance')->name('op-center.clairvoyance');
            $router->get('op-center/{dominion}')->uses('Dominion\OpCenterController@getDominion')->name('op-center.show');
            $router->get('op-center/{dominion}/{type}')->uses('Dominion\OpCenterController@getDominionArchive')->name('op-center.archive');

            // Bounty Board
            $router->get('bounty-board')->uses('Dominion\BountyController@getBountyBoard')->name('bounty-board');
            $router->get('bounty-board/observe/{target}')->uses('Dominion\BountyController@getToggleObservation')->name('bounty-board.observe');
            $router->get('bounty-board/{target}/{type}')->uses('Dominion\BountyController@getCreateBounty')->name('bounty-board.create');
            $router->get('bounty-board/{target}/{type}/delete')->uses('Dominion\BountyController@getDeleteBounty')->name('bounty-board.delete');

            // Government
            $router->get('government')->uses('Dominion\GovernmentController@getIndex')->name('government');
            $router->post('government/monarch')->uses('Dominion\GovernmentController@postMonarch')->name('government.monarch');
            $router->post('government/appointments')->uses('Dominion\GovernmentController@postAppointments')->name('government.appointments');
            $router->post('government/realm')->uses('Dominion\GovernmentController@postRealm')->name('government.realm');
            $router->post('government/royal-guard/join')->uses('Dominion\GovernmentController@postJoinRoyalGuard')->name('government.royal-guard.join');
            $router->post('government/elite-guard/join')->uses('Dominion\GovernmentController@postJoinEliteGuard')->name('government.elite-guard.join');
            $router->post('government/black-guard/join')->uses('Dominion\GovernmentController@postJoinBlackGuard')->name('government.black-guard.join');
            $router->post('government/royal-guard/leave')->uses('Dominion\GovernmentController@postLeaveRoyalGuard')->name('government.royal-guard.leave');
            $router->post('government/elite-guard/leave')->uses('Dominion\GovernmentController@postLeaveEliteGuard')->name('government.elite-guard.leave');
            $router->post('government/black-guard/leave')->uses('Dominion\GovernmentController@postLeaveBlackGuard')->name('government.black-guard.leave');
            $router->post('government/black-guard/cancel')->uses('Dominion\GovernmentController@postCancelLeaveBlackGuard')->name('government.black-guard.cancel');
            $router->post('government/war/declare')->uses('Dominion\GovernmentController@postDeclareWar')->name('government.war.declare');
            $router->post('government/war/cancel')->uses('Dominion\GovernmentController@postCancelWar')->name('government.war.cancel');
            $router->post('government/advisors')->uses('Dominion\GovernmentController@postAdvisors')->name('government.advisors');

            // Journal
            $router->get('journal/{id?}')->uses('Dominion\JournalController@getJournal')->name('journal');
            $router->post('journal')->uses('Dominion\JournalController@postCreate')->name('journal.create');
            $router->post('journal/{journal}')->uses('Dominion\JournalController@postUpdate')->name('journal.update');
            $router->get('journal/{journal}/delete')->uses('Dominion\JournalController@getDelete')->name('journal.delete');
            $router->post('journal/{journal}/delete')->uses('Dominion\JournalController@postDelete');

            // Rankings
            $router->get('rankings/{type?}')->uses('Dominion\RankingsController@getRankings')->name('rankings');

            // Realm
            $router->get('realm/{realmNumber?}')->uses('Dominion\RealmController@getRealm')->where('realmNumber', '[0-9]+')->name('realm');
            $router->post('realm/change-realm')->uses('Dominion\RealmController@postChangeRealm')->name('realm.change-realm');

            // Town Crier
            $router->get('town-crier/{realmNumber?}')->uses('Dominion\TownCrierController@getIndex')->where('realmNumber', '[0-9]+')->name('town-crier');

            // World
            $router->get('world')->uses('Dominion\WorldController@getIndex')->name('world');
            $router->get('world/valor/{realm}')->uses('Dominion\WorldController@getValor')->where('realm', '[0-9]+')->name('world.valor');

            // Misc
            $router->get('misc/abandon')->uses('Dominion\MiscController@getAbandonDominion')->name('misc.abandon');
            $router->post('misc/abandon')->uses('Dominion\MiscController@postAbandonDominion');
            $router->post('misc/abandon/cancel')->uses('Dominion\MiscController@postCancelAbandonDominion')->name('misc.abandon.cancel');
            $router->post('misc/clear-notifications')->uses('Dominion\MiscController@postClearNotifications')->name('misc.clear-notifications');
            $router->post('misc/close-pack')->uses('Dominion\MiscController@postClosePack')->name('misc.close-pack');
            $router->post('misc/join-pack')->uses('Dominion\MiscController@postJoinPack')->name('misc.join-pack');
            $router->post('misc/report')->uses('Dominion\MiscController@postReport')->name('misc.report');
            $router->get('misc/restart')->uses('Dominion\MiscController@getRestartDominion')->name('misc.restart');
            $router->post('misc/restart')->uses('Dominion\MiscController@postRestartDominion');
            $router->post('misc/rename')->uses('Dominion\MiscController@postRenameDominion')->name('misc.rename');
            $router->get('misc/settings')->uses('Dominion\MiscController@getDominionSettings')->name('misc.settings');
            $router->post('misc/settings')->uses('Dominion\MiscController@postDominionSettings');
            $router->post('misc/town-crier-default/{realmNumber?}')->uses('Dominion\MiscController@postTownCrierDefault')->where('realmNumber', '[0-9]+')->name('misc.town-crier-default');
            $router->post('misc/api-key/generate')->uses('Dominion\MiscController@postGenerateApiKey')->name('misc.api-key.generate');
            $router->post('misc/api-key/revoke')->uses('Dominion\MiscController@postRevokeApiKey')->name('misc.api-key.revoke');
            $router->get('misc/tick')->uses('Dominion\MiscController@getTickDominion')->name('misc.tick');
            $router->get('misc/undo-tick')->uses('Dominion\MiscController@getUndoTickDominion')->name('misc.undo-tick');

            // Protection
            // todo: move pack/restart/rename/tick
            $router->get('protection/buildings')->uses('Dominion\ProtectionController@getBuildings')->name('protection.buildings');
            $router->post('protection/buildings')->uses('Dominion\ProtectionController@postBuildings');
            $router->get('protection/import-log')->uses('Dominion\ProtectionController@getImportLog')->name('protection.import-log');
            $router->post('protection/import-log')->uses('Dominion\ProtectionController@postImportLog');
            $router->post('automation/protection')->uses('Dominion\ProtectionController@postAutomateProtection')->name('protection.automate');

            // Debug
            // todo: remove me later
            $router->get('debug')->uses('DebugController@getIndex');
            $router->get('debug/design')->uses('DebugController@getDesign');
            $router->get('debug/dump')->uses('DebugController@getDump');

        });

    });

});

// Scribes

$router->group(['prefix' => 'scribes', 'as' => 'scribes.'], static function (Router $router) {

    $router->get('/')->uses('ScribesController@getOverview')->name('overview');
    $router->get('races')->uses('ScribesController@getRaces')->name('races');
    $router->get('all-races')->uses('ScribesController@getAllRaces')->name('all-races');
    $router->get('legacy-races')->uses('ScribesController@getLegacyRaces')->name('legacy-races');
    $router->get('construction')->uses('ScribesController@getConstruction')->name('construction');
    $router->get('espionage')->uses('ScribesController@getEspionage')->name('espionage');
    $router->get('magic')->uses('ScribesController@getMagic')->name('magic');
    $router->get('tech')->uses('ScribesController@getTechs')->name('techs');
    $router->get('legacy-tech')->uses('ScribesController@getLegacyTechs')->name('legacy-techs');
    $router->get('heroes')->uses('ScribesController@getHeroes')->name('heroes');
    $router->get('wonders')->uses('ScribesController@getWonders')->name('wonders');
    $router->get('{race}')->uses('ScribesController@getRace')->name('race');

});

// Valhalla

$router->group(['prefix' => 'valhalla', 'as' => 'valhalla.'], static function (Router $router) {

    $router->get('/')->uses('ValhallaController@getIndex')->name('index');
    $router->get('league/{league}')->uses('ValhallaController@getLeague')->name('league');
    $router->get('league/{league}/{type}')->uses('ValhallaController@getLeagueType')->name('league.type');
    $router->get('round/{round}')->uses('ValhallaController@getRound')->name('round');
    $router->get('round/{round}/{type}')->uses('ValhallaController@getRoundType')->name('round.type');
    $router->get('user/search')->uses('ValhallaController@getUserSearch')->name('user.search');
    $router->get('user/{user}')->uses('ValhallaController@getUser')->name('user');

});

// Staff

$router->group(['middleware' => ['auth', 'role:Developer|Administrator|Moderator'], 'prefix' => 'staff', 'as' => 'staff.'], static function (Router $router) {

    $router->get('/')->uses('Staff\StaffController@getIndex')->name('index');
    $router->get('/audit')->uses('Staff\StaffController@getAudit')->name('audit');

    // Administrator
    $router->group(['middleware' => 'role:Administrator', 'prefix' => 'administrator', 'as' => 'administrator.'], static function (Router $router) {

        // Anti-Cheat
        $router->get('crosslogs', 'Staff\Administrator\DominionController@getCrosslogs')->name('crosslogs');
        $router->get('invasions', 'Staff\Administrator\DominionController@getInvasions')->name('invasions');
        $router->get('theft', 'Staff\Administrator\DominionController@getTheft')->name('theft');
        $router->get('repeat-invasions', 'Staff\Administrator\DominionController@getRepeatInvasions')->name('repeat-invasions');
        $router->get('ip-lookups', 'Staff\Administrator\OriginLookupController@getIndex')->name('ip-lookups');
        $router->post('ip-lookups', 'Staff\Administrator\OriginLookupController@postIndex');
        $router->get('ip-lookups/report', 'Staff\Administrator\OriginLookupController@getReport')->name('ip-lookups.report');

        $router->resource('dominions', 'Staff\Administrator\DominionController');
        $router->get('users/{user}/take-over', 'Staff\Administrator\UserController@takeOver')->name('users.take-over');
        $router->post('users/{user}/origin-lookup', 'Staff\Administrator\UserController@performOriginLookup')->name('users.origin-lookup');
        $router->resource('users', 'Staff\Administrator\UserController');

        // Raids
        $router->get('raids', 'Staff\Administrator\RaidController@getIndex')->name('raids.index');
        $router->get('raids/create', 'Staff\Administrator\RaidController@getCreate')->name('raids.create');
        $router->post('raids/create', 'Staff\Administrator\RaidController@postCreate');
        $router->get('raids/{raid}', 'Staff\Administrator\RaidController@getShow')->name('raids.show');
        $router->get('raids/{raid}/edit', 'Staff\Administrator\RaidController@getEdit')->name('raids.edit');
        $router->post('raids/{raid}/edit', 'Staff\Administrator\RaidController@postEdit');
        $router->get('raids/{raid}/delete', 'Staff\Administrator\RaidController@getDelete')->name('raids.delete');
        $router->post('raids/{raid}/delete', 'Staff\Administrator\RaidController@postDelete');

        // Raid Objectives
        $router->get('raids/{raid}/objectives/create', 'Staff\Administrator\RaidController@getCreateObjective')->name('raids.objectives.create');
        $router->post('raids/{raid}/objectives/create', 'Staff\Administrator\RaidController@postCreateObjective');
        $router->get('raids/{raid}/objectives/{objective}', 'Staff\Administrator\RaidController@getShowObjective')->name('raids.objectives.show');
        $router->get('raids/{raid}/objectives/{objective}/edit', 'Staff\Administrator\RaidController@getEditObjective')->name('raids.objectives.edit');
        $router->post('raids/{raid}/objectives/{objective}/edit', 'Staff\Administrator\RaidController@postEditObjective');
        $router->get('raids/{raid}/objectives/{objective}/delete', 'Staff\Administrator\RaidController@getDeleteObjective')->name('raids.objectives.delete');
        $router->post('raids/{raid}/objectives/{objective}/delete', 'Staff\Administrator\RaidController@postDeleteObjective');

        // Raid Objective Tactics
        $router->get('raids/{raid}/objectives/{objective}/tactics/create', 'Staff\Administrator\RaidController@getCreateTactic')->name('raids.objectives.tactics.create');
        $router->post('raids/{raid}/objectives/{objective}/tactics/create', 'Staff\Administrator\RaidController@postCreateTactic');
        $router->get('raids/{raid}/objectives/{objective}/tactics/{tactic}/edit', 'Staff\Administrator\RaidController@getEditTactic')->name('raids.objectives.tactics.edit');
        $router->post('raids/{raid}/objectives/{objective}/tactics/{tactic}/edit', 'Staff\Administrator\RaidController@postEditTactic');
        $router->get('raids/{raid}/objectives/{objective}/tactics/{tactic}/delete', 'Staff\Administrator\RaidController@getDeleteTactic')->name('raids.objectives.tactics.delete');
        $router->post('raids/{raid}/objectives/{objective}/tactics/{tactic}/delete', 'Staff\Administrator\RaidController@postDeleteTactic');

        // Rounds
        $router->get('rounds', 'Staff\Administrator\RoundController@getIndex')->name('rounds.index');
        $router->get('rounds/create', 'Staff\Administrator\RoundController@getCreate')->name('rounds.create');
        $router->post('rounds/create', 'Staff\Administrator\RoundController@postCreate');
        $router->get('rounds/{round}', 'Staff\Administrator\RoundController@getShow')->name('rounds.show');
        $router->get('rounds/{round}/edit', 'Staff\Administrator\RoundController@getEdit')->name('rounds.edit');
        $router->post('rounds/{round}/edit', 'Staff\Administrator\RoundController@postEdit');

        // Round Perks
        $router->get('rounds/{round}/perks/create', 'Staff\Administrator\RoundPerkController@getCreate')->name('rounds.perks.create');
        $router->post('rounds/{round}/perks/create', 'Staff\Administrator\RoundPerkController@postCreate');
        $router->get('rounds/{round}/perks/{perk}/edit', 'Staff\Administrator\RoundPerkController@getEdit')->name('rounds.perks.edit');
        $router->post('rounds/{round}/perks/{perk}/edit', 'Staff\Administrator\RoundPerkController@postEdit');
        $router->post('rounds/{round}/perks/{perk}/delete', 'Staff\Administrator\RoundPerkController@postDelete')->name('rounds.perks.delete');
        $router->post('rounds/{round}/storylines', 'Staff\Administrator\RoundStorylineController@postCreate')->name('rounds.storylines.create');
        $router->post('rounds/{round}/storylines/{event}/delete', 'Staff\Administrator\RoundStorylineController@postDelete')->name('rounds.storylines.delete');

        // Hero Tournaments
        $router->get('hero-tournaments', 'Staff\Administrator\HeroTournamentController@getIndex')->name('hero-tournaments.index');
        $router->get('hero-tournaments/create', 'Staff\Administrator\HeroTournamentController@getCreate')->name('hero-tournaments.create');
        $router->post('hero-tournaments/create', 'Staff\Administrator\HeroTournamentController@postCreate');
        $router->get('hero-tournaments/{heroTournament}', 'Staff\Administrator\HeroTournamentController@getShow')->name('hero-tournaments.show');
        $router->get('hero-tournaments/{heroTournament}/edit', 'Staff\Administrator\HeroTournamentController@getEdit')->name('hero-tournaments.edit');
        $router->post('hero-tournaments/{heroTournament}/edit', 'Staff\Administrator\HeroTournamentController@postEdit');
        $router->get('hero-tournaments/{heroTournament}/delete', 'Staff\Administrator\HeroTournamentController@getDelete')->name('hero-tournaments.delete');
        $router->post('hero-tournaments/{heroTournament}/delete', 'Staff\Administrator\HeroTournamentController@postDelete');

    });

    // Moderator
    $router->group(['middleware' => 'role:Administrator|Moderator', 'prefix' => 'moderator', 'as' => 'moderator.'], static function (Router $router) {

        $router->get('dominions/{dominion}/event/{gameEvent}', 'Staff\Moderator\DominionController@showGameEvent')->name('dominion.event');
        $router->get('dominions/{dominion}/activity', 'Staff\Moderator\DominionController@showUserActivity')->name('dominion.activity');
        $router->post('dominions/{dominion}/lock', 'Staff\Moderator\DominionController@lockDominion')->name('dominion.lock');
        $router->post('dominions/{dominion}/unlock', 'Staff\Moderator\DominionController@unlockDominion')->name('dominion.unlock');
        $router->resource('dominions', 'Staff\Moderator\DominionController');

    });

});
