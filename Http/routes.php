<?php

use Illuminate\Support\Facades\Route;

Route::group([
    'middleware' => ['web', 'auth', 'roles'],
    'roles' => ['admin'],
    'prefix' => \Helper::getSubdirectory(),
    'namespace' => 'Modules\FCleaner\Http\Controllers',
], function () {
    Route::get('/fcleaner', 'CleanupController@index')->name('fcleaner.index');
    Route::post('/fcleaner/preview', 'CleanupController@preview')->name('fcleaner.preview');
    Route::post('/fcleaner/apply', 'CleanupController@apply')->name('fcleaner.apply');
    Route::get('/fcleaner/schedules', 'ScheduleController@index')->name('fcleaner.schedules');
    Route::get('/fcleaner/schedules/history', 'ScheduleController@history')->name('fcleaner.schedules.history');
    Route::get('/fcleaner/schedules/history/{id}', 'ScheduleController@run')->name('fcleaner.schedules.run');
    Route::post('/fcleaner/schedules', 'ScheduleController@save')->name('fcleaner.schedules.save');
    Route::match(['put', 'post'], '/fcleaner/schedules/{id}', 'ScheduleController@update')->name('fcleaner.schedules.update');
    Route::post('/fcleaner/schedules/{id}/filters', 'ScheduleController@saveFilters')->name('fcleaner.schedules.filters');
    Route::post('/fcleaner/schedules/{id}/preview', 'CleanupController@previewSchedule')->name('fcleaner.schedules.preview');
    Route::post('/fcleaner/schedules/{id}/toggle', 'ScheduleController@toggle')->name('fcleaner.schedules.toggle');
    Route::delete('/fcleaner/schedules/{id}', 'ScheduleController@destroy')->name('fcleaner.schedules.destroy');
});
