<?php
/*
This file is part of SeAT

Copyright (C) 2026 Goem Funaila

This program is free software; you can redistribute it and/or modify
it under the terms of the GNU General Public License as published by
the Free Software Foundation; either version 2 of the License, or
(at your option) any later version.

This program is distributed in the hope that it will be useful,
but WITHOUT ANY WARRANTY; without even the implied warranty of
MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
GNU General Public License for more details.

You should have received a copy of the GNU General Public License along
with this program; if not, write to the Free Software Foundation, Inc.,
51 Franklin Street, Fifth Floor, Boston, MA 02110-1301 USA.
*/

namespace Goemktg\Seat\SeatCustomPlugin;

use Goemktg\Seat\SeatCustomPlugin\Commands\SyncFollowedDoctrines;
use Goemktg\Seat\SeatCustomPlugin\Commands\SyncSquadsWithRoles;
use Goemktg\Seat\SeatCustomPlugin\Services\CorporationAccess;
use Goemktg\Seat\SeatCustomPlugin\Services\DoctrineSync\DoctrineClient;
use Goemktg\Seat\SeatCustomPlugin\Services\IndustryRefreshes;
use Goemktg\Seat\SeatCustomPlugin\Services\OAuth\CacheGrantStore;
use Goemktg\Seat\SeatCustomPlugin\Support\OAuth\ClientRegistry;
use Goemktg\Seat\SeatCustomPlugin\Support\OAuth\OAuthServer;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Seat\Services\AbstractSeatPlugin;

/**
 * Class SeatCustomPluginServiceProvider.
 *
 * @package Goemktg\\Seat\\SeatCustomPlugin
 */
class SeatCustomPluginServiceProvider extends AbstractSeatPlugin
{
    public function boot()
    {
        $this->add_commands();

        $this->record_industry_refreshes();
        
        $this->add_routes();

        $this->add_publications();

        $this->add_views();

        $this->add_translations();

        $this->add_migrations();

        $this->add_menu_gate();
    }

    /**
     * The sidebar can only check an ability without a corporation, so this
     * global ability passes when the corporation-scoped one passes for any corporation.
     */
    private function add_menu_gate(): void
    {
        $this->app->scoped(CorporationAccess::class);

        Gate::define(CorporationAccess::MENU, fn ($user) => $this->app->make(CorporationAccess::class)->any($user));

        // The Inventory group and its My Stock entry are for every signed-in user: My Stock reads only the
        // user's own characters. The pages never rely on this gate; it only shows or hides the menu.
        Gate::define(CorporationAccess::INVENTORY_MENU, fn ($user) => true);

        // Fuel: shown to anyone; the page lists only corporations whose structures the user may see.
        // A cheap menu check, because the sidebar asks on every page.
        Gate::define(CorporationAccess::FUEL_MENU, fn ($user) => true);
    }

    public function register()
    {
        // $this->mergeConfigFrom(__DIR__ . '/Config/mumble.config.php', 'mumble.config');
        $this->mergeConfigFrom(__DIR__ . '/Config/custom-plugin.locale.php', 'custom-plugin.locale');
        $this->mergeConfigFrom(__DIR__ . '/Config/custom-plugin.doctrine-sync.php', 'custom-plugin.doctrine-sync');
        $this->app->bind(DoctrineClient::class, static fn () => DoctrineClient::fromConfig());
        $this->mergeConfigFrom(__DIR__ . '/Config/custom-plugin.oauth.php', 'custom-plugin.oauth');
        // bind, not singleton: the clients file is read and checked again for every OAuth request
        $this->app->bind(OAuthServer::class, static function (): OAuthServer {
            $file = config('custom-plugin.oauth.clients_file');
            $clients = ClientRegistry::fromFile(is_string($file) ? $file : null);
            if (is_string($file) && $file !== '' && ! $clients->enabled()) {
                // the reason names no value from the file, so no secret hash reaches the log
                Log::warning('custom-plugin: OAuth is off, the clients file was rejected', [
                    'path' => $file,
                    'reason' => $clients->problem(),
                ]);
            }

            return new OAuthServer($clients, new CacheGrantStore(Cache::store()));
        });

        // Overload sidebar with your package menu entries
        $this->mergeConfigFrom(__DIR__ . '/Config/package.sidebar.php', 'package.sidebar');

        // Doctrine hangar check: corporation-scoped so roles can be limited per corporation
        $this->registerPermissions(__DIR__ . '/Config/custom-plugin.corporation-permissions.php', 'corporation');
    }

    /**
     * Register cli commands.
     */
    private function add_commands()
    {
        $this->commands([
            SyncSquadsWithRoles::class,
            SyncFollowedDoctrines::class,
        ]);
    }

    /**
     * Include routes.
     */
    private function add_routes()
    {
        $this->loadRoutesFrom(__DIR__ . '/Http/routes.php');
    }

    /**
     * Add content which must be published (generally, configuration files or static ones).
     */
    private function add_publications()
    {
        $this->publishes(['public', 'seat']);
    }

    /**
     * Import translations.
     */
    private function add_translations()
    {
        $this->loadTranslationsFrom(__DIR__ . '/resources/lang', 'custom-plugin');
    }

    /**
     * Import views.
     */
    private function add_views()
    {
        $this->loadViewsFrom(__DIR__ . '/resources/views', 'custom-plugin');
    }

    /**
     * Import database migrations.
     */
    private function add_migrations()
    {
        $this->loadMigrationsFrom(__DIR__ . '/database/migrations/');
    }

    /**
     * SeAT keeps no time of an owner's last successful refresh, see IndustryRefreshes.
     * pipeThrough replaces the bus's pipes rather than adding to them; SeAT sets none of its own.
     */
    private function record_industry_refreshes()
    {
        $this->app->make(Dispatcher::class)->pipeThrough([IndustryRefreshes::class]);
    }

    /**
     * Return the plugin public name as it should be displayed into settings.
     *
     * @return string
     * @example SeAT Web
     *
     */
    public function getName(): string
    {
        return 'SeAT Custom Plugin';
    }

    /**
     * Return the plugin repository address.
     *
     * @example https://github.com/eveseat/web
     *
     * @return string
     */
    public function getPackageRepositoryUrl(): string
    {
        return 'https://github.com/goemktg/seat-custom-plugin';
    }

    /**
     * Return the plugin technical name as published on package manager.
     *
     * @return string
     * @example web
     *
     */
    public function getPackagistPackageName(): string
    {
        return 'seat-custom-plugin';
    }

    /**
     * Return the plugin vendor tag as published on package manager.
     *
     * @return string
     * @example eveseat
     *
     */
    public function getPackagistVendorName(): string
    {
        return 'goemktg';
    }

}
