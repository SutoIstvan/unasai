<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Mailgun, Postmark, AWS and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'postmark' => [
        'key' => env('POSTMARK_API_KEY'),
    ],

    'resend' => [
        'key' => env('RESEND_API_KEY'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

    'openai' => [
        'api_key' => env('OPENAI_API_KEY'),
    ],

    'unas' => [
        'api_key' => env('UNAS_API_KEY'),
        'base_url' => env('UNAS_BASE_URL', 'https://api.unas.eu/shop/'),
        'vat' => env('UNAS_VAT', '27%'),
        'timeout' => env('UNAS_TIMEOUT', 30),
        'connect_timeout' => env('UNAS_CONNECT_TIMEOUT', 10),
        'storage_timeout' => env('UNAS_STORAGE_TIMEOUT', 600),
        'storage_folder' => env('UNAS_STORAGE_FOLDER', 'csatolmanyok'),
        'storage_batch_size' => env('UNAS_STORAGE_BATCH_SIZE', 20),
        // Файлы из описаний старого сайта больше этого размера (МБ) не загружаются в хранилище UNAS
        'legacy_file_max_mb' => env('UNAS_LEGACY_FILE_MAX_MB', 20),
        // Один setStorage (лимит 30/час): до N файлов и до M МБ — UNAS сам скачивает их по URL
        'legacy_file_batch_size' => env('UNAS_LEGACY_FILE_BATCH_SIZE', 50),
        'legacy_file_batch_mb' => env('UNAS_LEGACY_FILE_BATCH_MB', 50),
        // Адрес витрины UNAS (для ссылок «открыть в UNAS» в админке)
        'shop_url' => env('UNAS_SHOP_URL', 'https://mala2.unas.hu'),
        // Страница-блог в UNAS, куда переносятся новости старого сайта (ищется по SEO-URL), и автор записей
        'news_page_sef' => env('UNAS_NEWS_PAGE_SEF', 'hirek'),
        'news_author' => env('UNAS_NEWS_AUTHOR', 'FloraPack'),
        // Страница-раздел «Képgaléria» в UNAS (создаётся автоматически), под ней — страницы галерей
        'gallery_page_sef' => env('UNAS_GALLERY_PAGE_SEF', 'kepgaleria'),
        'gallery_page_name' => env('UNAS_GALLERY_PAGE_NAME', 'Képgaléria'),
        'product_batch_size' => env('UNAS_PRODUCT_BATCH_SIZE', 50),
        'customer_batch_size' => env('UNAS_CUSTOMER_BATCH_SIZE', 50), // 100 = «массовый» лимит UNAS (30/час)
        'order_batch_size' => env('UNAS_ORDER_BATCH_SIZE', 50),
        // Картинки товаров MySQL-каталога: encoded — скачиваем и шлём base64 (появляются сразу),
        // url — UNAS сам скачивает по ссылке по своему расписанию (с задержкой)
        'product_image_import' => env('UNAS_PRODUCT_IMAGE_IMPORT', 'encoded'),
        // Сколько картинок старого сайта скачивать одновременно (encoded-режим)
        'image_download_concurrency' => env('UNAS_IMAGE_DOWNLOAD_CONCURRENCY', 8),
        // Максимальный размер одного setProduct с картинками в base64 (МБ)
        'product_request_max_mb' => env('UNAS_PRODUCT_REQUEST_MAX_MB', 20),
        // Вызовов в час (скользящее окно), с запасом от лимитов UNAS PREMIUM.
        // ":multi" — запрос сразу нескольких записей. По документации 30/час, но на практике UNAS банил уже после ~4 вызовов
        // в час (вероятно, считает и другие запросы с этого IP), поэтому держим большой запас.
        // Для VIP можно поднять global и одиночные лимиты.
        'rate_limits' => [
            'global' => (int) env('UNAS_RATE_GLOBAL', 1800),
            'login' => 50,
            'getProduct' => 900,
            'getProduct:multi' => (int) env('UNAS_RATE_MULTI', 10),
            'setProduct' => 900,
            'setStock' => 900,
            'getCategory' => 900,
            'getCategory:multi' => (int) env('UNAS_RATE_MULTI', 10),
            'setCategory' => 900,
            'setCustomer' => 900,
            'setCustomer:multi' => (int) env('UNAS_RATE_MULTI', 10),
            'setOrder' => 900,
            // Одиночные запросы выборочной сверки (по e-mail / ключу заказа)
            'getCustomer' => 900,
            'getOrder' => 900,
            // Список заказов (до 500 за вызов): у UNAS 30 вызовов/час
            'getOrder:multi' => 25,
            // Купоны: 30 вызовов/час при любом количестве купонов
            'setCoupon' => 25,
            'getCoupon' => 25,
            'setSticker' => 100,
            'getSticker' => 100,
            'getProductParameter' => 100,
            'setProductParameter' => 100,
            // UNAS: getStorage/setStorage и get/setPageContent — 30 вызовов/час на PREMIUM, 90 на VIP (берём с запасом)
            'getStorage' => (int) env('UNAS_RATE_STORAGE', 28),
            'setStorage' => (int) env('UNAS_RATE_STORAGE', 28),
            'getPageContent' => (int) env('UNAS_RATE_STORAGE', 28),
            'setPageContent' => (int) env('UNAS_RATE_STORAGE', 28),
        ],
        'image_hosts' => array_values(array_filter(array_map(
            'trim',
            explode(',', env('UNAS_IMAGE_HOSTS', 'florapack.hu')),
        ))),
    ],

];
