<?php

/*
|--------------------------------------------------------------------------
| API Routes
|--------------------------------------------------------------------------
|
| Here is where you can register API routes for your application. These
| routes are loaded by the RouteServiceProvider within a group which
| is assigned the "api" middleware group. Enjoy building your API!
|
*/

Route::namespace('Api')->name('api.')->group(function () {
    Route::namespace('V1')->name('v1.')->prefix('v1')->group(function () {
        Route::namespace('Auth')->name('auth.')->prefix('auth')->group(function () {

            Route::group(['middleware' => 'cors'], function() {
                Route::post('identify', 'SessionsController@identify')->name('identify');
                Route::post('signin', 'SessionsController@signin')->name('signin');

                Route::middleware('auth:api')->group(function () {
                    Route::post('signout', 'SessionsController@signout')->name('signout');
                    Route::post('refresh', 'SessionsController@refresh')->name('refresh');
                    Route::post('user', 'SessionsController@user')->name('user');
                });
    
                Route::name('password.')->prefix('password')->group(function () {
                    Route::post('request', 'ForgotPasswordController@sendResetLinkEmail')->name('request');
                    Route::patch('reset/{token}', 'ResetPasswordController@reset')->name('reset');
                });

                
            });
            

          
        });

        Route::middleware('auth:api')->group(function () {

            Route::group(['middleware' => 'cors'], function() {
                Route::namespace('Settings')->prefix('settings')->name('settings.')->group(function () {
                    Route::patch('profile', 'ProfileController@update')->name('profile');

                    Route::prefix('account')->name('account.')->group(function () {
                        Route::patch('password', 'AccountController@updatePassword')->name('password');
                        Route::patch('credentials', 'AccountController@updateCredentials')->name('credentials');
                    });
                });

                Route::resource('roles', 'RolesController');
                
                Route::get('users/options', 'UsersController@options');
                Route::resource('users', 'UsersController', ['except' => ['edit', 'create']]);
                Route::prefix('users')->name('users.')->group(function () {
                    Route::patch('{user}/restore', 'UsersController@restore')->name('restore');

                    Route::patch('{user}/change-password', 'Auth\ChangePasswordController@changePassword');

                    Route::prefix('{user}/avatar')->name('avatar.')->group(function () {
                        Route::post('/', 'UsersController@storeAvatar')->name('store');
                        Route::delete('/', 'UsersController@destroyAvatar')->name('destroy');
                    });
                });

                Route::get('images/{id}', 'ImageController@showImage');

                // Cambio de estado individual y masivo de pedidos
                Route::put('orders/{order}/status', 'OrdersController@updateStatus');
                Route::put('orders/bulk-status', 'OrdersController@bulkUpdateStatus');

                Route::resource('orders', 'OrdersController');


                Route::get('orders/{order}/print',  'OrdersController@print');

                Route::resource('details', 'OrdersDetailsController');

                Route::get('customers/options', 'CustomersController@options');
                Route::resource('customers', 'CustomersController');
                Route::get('customers/{id}/account-entries', 'CustomersController@accountEntries');
                Route::get('customers/{id}/account-summary', 'CustomersController@accountSummary');
                Route::get('customers/{id}/orders', 'CustomersController@orders');

                Route::get('account-entries', 'AccountEntriesController@index');
                Route::post('account-entries', 'AccountEntriesController@store');
                Route::post('account-entries/bulk-validate', 'AccountEntriesController@bulkValidate');
                Route::get('account-entries/balance-summary', 'AccountEntriesController@balanceSummary');
                Route::get('account-entries/{account_entry}', 'AccountEntriesController@show');
                Route::put('account-entries/{account_entry}/validate', 'AccountEntriesController@validateEntry');
                Route::patch('account-entries/{account_entry}', 'AccountEntriesController@update');
                Route::delete('account-entries/{account_entry}', 'AccountEntriesController@destroy');

                Route::get('providers/options', 'ProvidersController@options');
                Route::resource('providers', 'ProvidersController');

                Route::get('zones/options', 'ZonesController@options');
                Route::resource('zones', 'ZonesController');

                Route::get('neighborhoods/options', 'NeighborhoodController@options');
                Route::resource('neighborhoods', 'NeighborhoodController');

                Route::get('categories/options', 'CategoriesController@options');
                Route::resource('categories', 'CategoriesController');

                Route::get('products/options', 'ProductsController@options');
                Route::resource('products', 'ProductsController');
                Route::get('products/{id}/sales-history', 'ProductsController@salesHistory');
                Route::get('products/{id}/stock-history', 'ProductsController@stockHistory');
                Route::get('products/{id}/price-history', 'ProductsController@priceHistory');

                Route::resource('promotions', 'PromotionController');

                Route::resource('stock', 'StockController');

                // Finance dashboard (new; does not modify existing endpoints)
                Route::get('finance/dashboard', 'FinanceDashboardController@index');
                Route::get('finance/dashboard/products', 'FinanceDashboardController@products');
                // Totales de gastos del rango (módulo de gastos, docs/module/gastos/index.md)
                Route::get('finance/expenses', 'FinanceDashboardController@expenses');

                // Rentabilidad por producto (costo por línea): admin y administración.
                Route::get('reports/profitability', 'ReportsController@profitability');

                // Página de Inicio (#56): resumen agregado por rol, una sola request.
                Route::get('home', 'HomeController@index');

                Route::resource('notifications', 'NotificationsController', ['except' => ['edit', 'create']]);

                Route::resource('deliveries', 'DeliveriesController');
                Route::get('deliveries/{delivery}/account-entries', 'DeliveriesController@accountEntries');
                Route::get('deliveries/{delivery}/cargas', 'DeliveriesController@cargas');
                Route::post('deliveries/{delivery}/add-pending-orders', 'DeliveriesController@addPendingOrders');
                Route::post('deliveries/{delivery}/orders', 'DeliveriesController@addOrder');
                Route::put('deliveries/{delivery}/orders/{order}', 'DeliveriesController@updateOrder');
                Route::put('deliveries/{delivery}/expenses', 'DeliveriesController@updateExpenses');
                Route::post('deliveries/{delivery}/start', 'DeliveriesController@start');
                Route::post('deliveries/{delivery}/finish', 'DeliveriesController@finish');
                Route::post('deliveries/{delivery}/close', 'DeliveriesController@close');

                // Sorteos v1 (docs/module/sorteos/index.md): no persiste nada.
                Route::get('raffles/participants', 'RafflesController@participants');
                Route::post('raffles/run', 'RafflesController@run');

                // Módulo de gastos v1 (docs/module/gastos/index.md)
                Route::get('expense-categories', 'ExpensesController@categories');
                Route::get('expenses', 'ExpensesController@index');
                Route::post('expenses', 'ExpensesController@store');
                Route::put('expenses/{expense}', 'ExpensesController@update');
                Route::delete('expenses/{expense}', 'ExpensesController@destroy');

            });
        });
    });
});
