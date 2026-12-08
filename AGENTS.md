# MageSuite_ProductTileWarmup

## Overview

- Module: `MageSuite_ProductTileWarmup`
- Namespace: `MageSuite\ProductTileWarmup`
- Package: `creativestyle/magesuite-product-tile-warmup`
- GitLab repo: `magesuite/product-tile-warmup`
- Project: reusable MageSuite module
- Depends on:
  - `MageSuite_WarmupCustomerCredentialsGenerator` (composer `creativestyle/magesuite-warmup-customer-credentials-generator`): creates the warmup customer per store and group and supplies its credentials (`CredentialsProviderLazyCreateDecorator`)
  - `MageSuite_ProductTile` (not declared): `Service\CacheKeyPrefixGenerator`, the tile cache key format
  - `Magento_CatalogSearch`, `Magento_Catalog`, `Magento_Customer` (not declared): warmup page blocks, login
- Admin config: MageSuite tab, section `product_tile_warmup` (groups `general`, `basic_auth`); almost all fields default scope only
- ACL: `MageSuite_ProductTileWarmup::config_product_tile_warmup`
- Config reader: `Helper/Configuration.php`

## Summary

Pre-generates MageSuite product tile cache entries so customers hit warm `block_html` cache. A cron starts long-running standalone PHP worker processes (outside Magento's object manager) that repeatedly request the special frontend page `tile/warmup` per store view and per configured customer group, logging in as generated warmup customers; each request renders a batch of products whose tiles are not yet in Redis. Workers back off when no tiles are left and reset when product cache tags or the whole cache are cleaned.

## Features

### 1. Worker startup (cron + CLI)

- Entry: cron `initialize_tile_warmup_worker` (`etc/crontab.xml`, schedule from `product_tile_warmup/general/cron_schedule`, default `*/10 * * * *`) → `Cron/InitializeTileWarmupWorker.php` → `Service/CliWorkerInitializer.php`; CLI `cache:warmup:generate-tile-warmup-worker-configuration` prints the config JSON
- Config: `general/crawling_enabled` (`1`), `customer_groups` (`0,1`), `disabled_store_views`, `worker_processes_configuration` (store → separate process group + group ID, `Block/System/Form/Field/ProcessesConfiguration.php`), `localhost_mode_enabled` (`0`), `debug_mode_enabled` (`0`), basic auth `basic_auth/username`, `password` (encrypted)
- Logic:
  - writes `var/tile_warmup/worker_config.json` (`Service/Config/WorkerConfigGenerator.php`): per store the warmup URL, login URLs, customer groups with credentials, optional basic auth, `app/etc/env.php` path
  - per process group runs `php <module>/Worker/cli warmup:worker --configuration_file=… --group_id=… --store_id=…` in the background, unless `ps auxww` already shows that group
- Gotchas:
  - the JSON file holds warmup customer passwords and the decrypted basic auth password in plain text
  - the shell command is concatenated without escaping; `group_id` comes from admin config
  - the running check is a substring match on `group_id=<n>`, so group `1` counts as running while group `10` runs

### 2. Worker loop (MGS-5335, IPET-1942)

- Entry: `Worker/cli` (own bootstrap: `vendor/autoload.php` only) → `Worker/CliCommand.php` → `Worker/Worker.php`; helpers in `Worker/`
- Config: `general/time_iteration_limit` (hours, default `24`; read straight from `core_config_data`), `localhost_mode_enabled`
- Logic:
  - MySQL `GET_LOCK('<db>_product_tile_warmup_<group>')` per group; a second worker for the same group exits
  - per store and customer group: log in when needed (`Worker/AccountLogin.php`, checks `customer/section/load` at most once a minute), then `HEAD tile/warmup` repeatedly; response headers `X-Rendered-Tiles-Count`, `X-Already-Warmed-Tiles-Count`
  - fewer than 100 rendered tiles ends the round and adds 10 s delay per store/group (max 5 min); a full batch resets the delay
  - reset: the flag `reset_warmup_worker` newer than the last reset clears all delays (checked every 5 s, at most once a minute)
  - time limit: the worker exits after `time_iteration_limit` hours to free leaked memory; cron starts a new one (MGS-5335)
  - localhost mode: requests go to `127.0.0.1:80` via `CURLOPT_RESOLVE` with the store `Host` header and `X-Forwarded-Proto: https`, URLs downgraded to `http` (IPET-1942: Cloudflare blocked the crawler)
  - Guzzle clients per store/group with cookie jars `var/tile_warmup/cookies_<store>_<group>.txt`, `timeout` 60 s; HTTP 401 stops the worker
- Gotchas:
  - worker code runs without Magento: raw PDO from `env.php` and unprefixed table names (`core_config_data`, `flag`), so table prefixes are not supported
  - the 100-tile threshold is hardcoded and independent of `product_limit`; a lower limit makes every round end after one request
  - debug log goes to `var/log/tile_warmup_debug.log`; the admin comment says `tile_warmup.log`

### 3. Warmup page `tile/warmup` (MGS-5236, MGS-5270)

- Entry: `etc/frontend/routes.xml` (front name `tile`, shared with magesuite-product-tile) → `Controller/Warmup/Index.php` (GET), layout `view/frontend/layout/tile_warmup_index.xml` (search result list with `Block/Product/ProductList/Toolbar.php`, all blocks `cacheable="false"`)
- Config: `general/product_limit` (default `100`)
- Logic:
  - toolbar page size = `product_limit`; the collection excludes product IDs whose tiles already exist in cache (`Model/GetWarmedUpProductsIds.php`) and sets `X-Already-Warmed-Tiles-Count`
  - plugin `Plugin/Catalog/Block/Product/ListProduct/ReturnAmountOfRenderedTiles.php` (`afterGetLoadedProductCollection`, frontend, no sortOrder) sets `X-Rendered-Tiles-Count` on `tile_warmup_index` only
  - plugins `Plugin/Controller/DisableProfilerInterface/NewRelic.php` (10) and `Tideways.php` (20) stop APM tracing for both warmup controllers
- Gotchas:
  - `GetWarmedUpProductsIds` reads the private Redis client of `Cm_Cache_Backend_Redis` (also behind `RemoteSynchronizedCache`) via reflection and scans `zc:k:???_TILE_<store>_<group>_<currency>_*`; with another cache backend or an `id_prefix` of a different length it returns nothing and every request re-renders the first products
  - which products the page lists depends on the default layer of the search result block; the controller does not create a search layer (not verified further)

### 4. Warmup customer login

- Entry: `Controller/Warmup/LoginPost.php` (POST, CSRF validation disabled)
- Logic: accepts only emails matching `s<store>-cg<group>+warmup@cache-warmup.<domain>`, authenticates, logs the customer in and deletes `mage-cache-sessid`

### 5. Worker reset triggers

- Plugin `Plugin/Framework/App/Cache/ResetWorkerWhenProductTagIsCleaned.php` (`afterClean` on `Magento\Framework\App\Cache`, global, no sortOrder): any `cat_p_<id>` tag saves flag `reset_warmup_worker`
- Observer `Observer/ResetWorkerWhenCacheIsFlushed.php` on `adminhtml_cache_flush_all` and `adminhtml_cache_flush_system` (adminhtml)

## Dead code

- `Plugin/Framework/App/Cache/TypeListInterface/ResetWorkerWhenCacheTypeIsCleaned.php` (reset on `block_html` clean) is not registered in any `di.xml` and has never been since its introduction; no caller found in `vendor/creativestyle` or `app/code`

## Known inaccuracies

- `etc/module.xml` sequences `MageSuite_WarmupCrawler`, which does not exist in the project; the module actually used is `MageSuite_WarmupCustomerCredentialsGenerator`
- Guzzle clients set `timeout` but no `connect_timeout`

## Tests

- Integration: `Test/Integration/Controller/Warmup/LoginPostTest.php` (non-warmup email, wrong password, success)
- `vendor/bin/phing tests:integration -Dfolder=vendor/creativestyle/magesuite-product-tile-warmup/Test/Integration/` (run as in `mgs-cli`)
- Not covered: worker loop, Redis scan, config generation, process startup
