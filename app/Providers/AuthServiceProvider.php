<?php

namespace App\Providers;

use App\Models\AccountEntry;
use App\Models\Delivery;
use App\Models\Expense;
use App\Policies\AccountEntryPolicy;
use App\Policies\DeliveryPolicy;
use App\Policies\ExpensePolicy;
use Illuminate\Support\Facades\Gate;
use Illuminate\Foundation\Support\Providers\AuthServiceProvider as ServiceProvider;

class AuthServiceProvider extends ServiceProvider
{
    /**
     * The policy mappings for the application.
     *
     * @var array
     */
    protected $policies = [
        'App\Model' => 'App\Policies\ModelPolicy',
        AccountEntry::class => AccountEntryPolicy::class,
        Delivery::class => DeliveryPolicy::class,
        Expense::class => ExpensePolicy::class,
    ];

    /**
     * Register any authentication / authorization services.
     *
     * @return void
     */
    public function boot()
    {
        $this->registerPolicies();

        //
    }
}
