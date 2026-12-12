<?php

use Illuminate\Routing\Router;

/** @var Router $router */
$router->group(['prefix' => 'v1', 'as' => 'api.'], static function (Router $router) {

    $router->group(['middleware' => ['bindings', 'throttle:60,1']], static function (Router $router) {
        $router->get('pbbg')->uses('ApiController@getPbbg');
        $router->post('bugsnag')->uses('ApiController@postBugsnag');
        $router->get('time', static function () {
            return response()
                ->json(['t' => now()->format('H:i:s')])
                ->header('Cache-Control', 'no-store');
        });
    });

    $router->group(['prefix' => 'dominion', 'middleware' => ['api', 'auth', 'dominionselected'], 'as' => 'dominion.'], static function (Router $router) {
        $router->get('invasion')->uses('Dominion\APIController@calculateInvasion')->name('invasion');
        $router->get('hero-battles/status')->uses('Dominion\APIController@heroBattleStatus')->name('hero-battles.status')->middleware('throttle:30,1');
    });

    $router->group(['prefix' => 'calculator', 'middleware' => ['api', 'auth'], 'as' => 'calculator.'], static function (Router $router) {
        $router->get('defense')->uses('Dominion\APIController@calculateDefense')->name('defense');
        $router->get('offense')->uses('Dominion\APIController@calculateOffense')->name('offense');
    });

    $router->group(['prefix' => 'user', 'middleware' => ['api', 'auth', 'dominionselected'], 'as' => 'user.'], static function (Router $router) {
        $router->get('feedback')->uses('Dominion\APIController@endorsePlayer')->name('feedback');
    });

    // Read-only public API: rounds, per-round dominion snapshots, town crier events.
    // Everything except the round list and dominions/me is unavailable until the round starts (roundstarted).
    $router->group(['prefix' => 'rounds', 'middleware' => ['bindings', 'throttle:60,1', 'scalarquery'], 'as' => 'rounds.'], static function (Router $router) {
        $router->get('/')->uses('Api\V1\RoundController@index')->name('index');
        $router->get('{round}/dominions')->uses('Api\V1\RoundController@dominions')->name('dominions')->middleware(['apikey:optional', 'roundstarted']);
        $router->get('{round}/realms')->uses('Api\V1\RoundController@realms')->name('realms')->middleware(['apikey:optional', 'roundstarted']);
        $router->get('{round}/events')->uses('Api\V1\RoundController@events')->name('events')->middleware('roundstarted');
    });

    // Read-only authenticated API: own dominion, realm advisors and op center via X-API-Key header.
    $router->group(['prefix' => 'dominions', 'middleware' => ['bindings', 'throttle:60,1', 'scalarquery', 'apikey'], 'as' => 'dominions.'], static function (Router $router) {
        $router->get('me')->uses('Api\V1\OpCenterController@me')->name('me');
        $router->get('me/advisors')->uses('Api\V1\AdvisorsController@index')->name('advisors');
        $router->get('me/op-center')->uses('Api\V1\OpCenterController@ops')->name('op-center')->middleware('roundstarted');
        $router->get('me/op-center/{target}')->uses('Api\V1\OpCenterController@opsForTarget')->name('op-center.target')->middleware('roundstarted');
        $router->get('me/op-center/{target}/{type}')->uses('Api\V1\OpCenterController@opsForTargetByType')->name('op-center.target.type')->middleware('roundstarted');
        $router->get('me/op-history')->uses('Api\V1\OpCenterController@history')->name('op-history')->middleware('roundstarted');
    });

});
