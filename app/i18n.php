<?php

$i = [
    'asn help' => [
        'en' => "Drops incoming packets from the selected networks on Botlight ports. This includes legitimate clients. Mirror's bridge IP is exempt.\n\nNetworks refresh daily. Reports arrive on Mondays at 09:00 and on the first day of each month. Tap an ASN to see its statistics.",
        'ru' => "На портах Botlight отбрасываются входящие пакеты из выбранных сетей, в том числе от обычных клиентов. IP моста исключён.\n\nСети обновляются ежедневно. Отчёты приходят по понедельникам в 09:00 и первого числа каждого месяца. Нажмите на номер ASN, чтобы открыть его статистику.",
    ],
    'asn empty' => ['en' => 'The list is empty. Add an ASN to enable blocking.', 'ru' => 'Список пуст. Для включения блокировки добавьте ASN.'],
    'asn prompt' => ['en' => 'Enter ASN numbers with or without AS, separated by commas or spaces. Up to 32 in total.', 'ru' => 'Введите номера с AS или без него через пробел или запятую. Всего можно добавить до 32 ASN.'],
    'asn invalid' => ['en' => 'Nothing added. Enter valid ASN numbers, up to 32 in total.', 'ru' => 'Ничего не добавлено. Проверьте номера и лимит в 32 ASN.'],
    'asn enable' => ['en' => 'Enable blocking', 'ru' => 'Включить блокировку'],
    'asn disable' => ['en' => 'Disable blocking', 'ru' => 'Выключить блокировку'],
    'asn pending' => ['en' => 'Waiting for the server. Refresh with 🔄. If this persists, check the updater, python3 and nftables.', 'ru' => 'Ждём подтверждения сервера. Нажмите 🔄. Если статус не меняется, проверьте службу обновлений, python3 и nftables.'],
    'asn failed' => ['en' => 'Could not confirm the firewall settings. Check nftables and the updater on the server.', 'ru' => 'Сервер не подтвердил применение правил. Проверьте nftables и службу обновлений на сервере.'],
    'asn stale' => ['en' => 'Network update failed. For these ASNs only previously verified prefixes, if any, are blocked', 'ru' => 'Сети не обновились. У этих ASN блокируются только ранее проверенные подсети, если они есть'],
    'asn no announcements' => ['en' => 'RIPEstat reports no currently announced networks.', 'ru' => 'По данным RIPEstat, сейчас нет анонсируемых подсетей.'],
    'asn fetch failed' => ['en' => 'Network update failed.', 'ru' => 'Не удалось обновить подсети.'],
    'asn cached' => ['en' => 'Blocking previously verified networks.', 'ru' => 'Блокируются ранее проверенные подсети.'],
    'asn not covered' => ['en' => 'No saved networks to block.', 'ru' => 'Сохранённых подсетей нет. Этот ASN пока не блокируется.'],
    'asn week from' => ['en' => 'Week starting', 'ru' => 'Неделя с'],
    'asn month from' => ['en' => 'Month starting', 'ru' => 'Месяц с'],
    'asn no stats' => ['en' => 'No data', 'ru' => 'Нет данных'],
    'asn comparison' => ['en' => 'Packets in the last two full weeks', 'ru' => 'Пакеты за две последние полные недели'],
    'asn need weeks' => ['en' => 'Comparison requires two consecutive full weeks.', 'ru' => 'Для сравнения нужны две полные недели подряд.'],
    'asn detail partial' => ['en' => 'Incomplete statistics. Earlier packets may be missing from the IP and port counts.', 'ru' => 'Статистика неполная. Часть пакетов могла не попасть в разбивку по портам и подсчёт IP.'],
    'asn week' => ['en' => 'Week', 'ru' => 'За неделю'],
    'asn month' => ['en' => 'Month', 'ru' => 'За месяц'],
    'asn packets' => ['en' => 'Packets dropped', 'ru' => 'Отброшено пакетов'],
    'asn ips' => ['en' => 'Unique source IPs', 'ru' => 'Уникальных IP'],
    'asn change' => ['en' => 'Packets vs last week', 'ru' => 'Пакеты к прошлой неделе'],
    'asn mtd' => ['en' => 'Packets this month', 'ru' => 'Пакетов с начала месяца'],
    'asn partial' => ['en' => 'Incomplete period or counters. A restart or the IP limit may affect the totals.', 'ru' => 'Статистика неполная. Возможны неполный период, перезагрузка или достижение лимита IP.'],
    'rule auto-update' => ['en' => 'Rule auto-update', 'ru' => 'Автообновление правил'],
    'min' => ['en' => 'min', 'ru' => 'мин'],
    'rule update note' => [
        'en' => "Choose how often sing-box and mihomo check these lists for changes.\n\n• PAC\n• Block\n• Domains and subnets with a selected exit\n\nSRS/MRS use the interval on each Ruleset card. This setting does not affect Process, Package, Happ or Xray.\n\nThe new interval takes effect when the device refreshes its subscription.",
        'ru' => "Выберите, как часто sing-box и mihomo будут проверять эти списки.\n\n• PAC\n• Блокировка\n• Домены и подсети с выбранным выходом\n\nДля SRS/MRS действует интервал из карточки Ruleset. Настройка не влияет на Process, Package, Happ и Xray.\n\nНовый интервал начнёт действовать после обновления подписки на устройстве.",
    ],
    'torrent block' => ['en' => 'Block torrents', 'ru' => 'Блокировать торренты'],
    'torrent note' => ['en' => 'Switching the torrent filter restarts Xray and may interrupt VLESS connections.', 'ru' => 'Переключение блокировки торрентов перезапускает Xray и может прервать подключения VLESS.'],
    'torrent cached' => ['en' => 'Tracker update failed. Using the last verified list.', 'ru' => 'Не удалось обновить трекеры. Используется последний проверенный список.'],
    'torrent image' => ['en' => 'Update the xr image in Settings before enabling the torrent filter.', 'ru' => 'Перед включением блокировки обновите образ xr в настройках.'],
    'torrent unavailable' => ['en' => 'Could not load and verify the tracker list. The filter remains off.', 'ru' => 'Не удалось загрузить и проверить список трекеров. Блокировка остаётся выключенной.'],
    'torrent failed' => ['en' => 'Could not confirm the change. Check Xray and the container logs.', 'ru' => 'Не удалось подтвердить изменение. Проверьте Xray и журнал контейнера.'],
    'happ auto' => ['en' => 'Auto', 'ru' => 'Авто'],
    'happ manual' => ['en' => 'Custom profile', 'ru' => 'Свой профиль'],
    'happ off' => ['en' => 'Off', 'ru' => 'Выключить'],
    'happ edit' => ['en' => 'Replace or delete profile', 'ru' => 'Заменить или удалить профиль'],
    'happ note' => ['en' => 'Auto uses active MetaCubeX geo categories. Other traffic goes direct. Both DNS modes use your AdGuard DoH. Refresh the subscription and reconnect.', 'ru' => 'Авто использует активные категории MetaCubeX из geo. Остальной трафик идёт напрямую. Оба режима DNS используют ваш AdGuard DoH. Обновите подписку и переподключитесь.'],
    'rs help' => ['en' => 'Tap a name to toggle it or an exit to edit. S = sing-box, M = mihomo, P = Process, A = Android package.', 'ru' => 'Нажмите на имя, чтобы переключить правило, или на выход для настройки. S — sing-box, M — mihomo, P — процесс, A — пакет Android.'],
    'rs ask name' => [
        'en' => 'Enter a name of up to 32 characters. Start with a letter or digit. Spaces and <code>. _ + @ ! -</code> are also allowed after the first character.',
        'ru' => 'Введите имя до 32 символов. Начните с буквы или цифры. Со второго символа также допустимы пробелы и <code>. _ + @ ! -</code>.',
    ],
    'rs ask links' => ['en' => 'Send one or two public HTTPS links (.srs and .mrs), separated by a space or newline. Send - to start with Process or Package.', 'ru' => 'Пришлите одну или две публичные HTTPS-ссылки (.srs и .mrs) через пробел или с новой строки. Чтобы начать с Process или Package, отправьте -'],
    'rs ask process' => ['en' => 'Send process names separated by commas or newlines. Use - to cancel.', 'ru' => 'Пришлите имена процессов через запятую или с новой строки. Для отмены отправьте -'],
    'rs ask package' => ['en' => 'Send Android package names separated by commas or newlines. Use - to cancel.', 'ru' => 'Пришлите имена пакетов Android через запятую или с новой строки. Для отмены отправьте -'],
    'rs bad app' => ['en' => 'Check the names. Use exact names without paths or wildcards.', 'ru' => 'Проверьте имена. Используйте точные названия без путей и масок.'],
    'rs edit apps' => ['en' => 'Tap a name to enable or disable it. Go back and save the card to apply changes.', 'ru' => 'Нажатие на имя включает или выключает запись. Вернитесь в карточку и нажмите «Сохранить».'],
    'rs apps' => ['en' => 'Explicit destinations, SRS/MRS and pcgate take priority over apps. Apps take priority over PAC. Refresh the subscription after edits.', 'ru' => 'Явные назначения, SRS/MRS и pcgate важнее приложений. Приложения важнее обычного PAC. После изменений обновите подписку.'],
    'rs app access' => ['en' => 'Each user gets an additional VLESS login for this exit and can use it in other apps. Changes may restart Xray.', 'ru' => 'Каждый пользователь получит дополнительный UUID для этого выхода и сможет применять его в других приложениях. Возможен перезапуск Xray.'],
    'rs ask srs' => ['en' => 'Send a public HTTPS link to an .srs file', 'ru' => 'Пришлите публичную HTTPS-ссылку на .srs'],
    'rs ask mrs' => ['en' => 'Send a public HTTPS link to an .mrs file', 'ru' => 'Пришлите публичную HTTPS-ссылку на .mrs'],
    'rs ask seconds' => ['en' => 'Refresh interval from 60s to 365d, e.g. 8h', 'ru' => 'Интервал обновления от 60s до 365d, например 8h'],
    'rs failed' => ['en' => 'Could not apply Ruleset. Check the source files, exit and Xray.', 'ru' => 'Не удалось применить Ruleset. Проверьте файлы, выбранный выход и Xray.'],
    'rs invalid' => ['en' => 'Use a unique name, a valid interval and at least one link, process or package.', 'ru' => 'Нужны уникальное имя, допустимый интервал и хотя бы одна ссылка, процесс или пакет.'],
    'rs scope' => ['en' => 'PROXY follows server settings. DIRECT bypasses the server. Main server uses the server’s own IP. This option, WARP and nodes apply to the combined lists for all VLESS users, including Happ.', 'ru' => 'PROXY следует настройкам сервера. DIRECT обходит сервер. Main server отправляет трафик с IP основного сервера. Этот выход, WARP и ноды действуют по объединённым спискам для всех пользователей VLESS, включая Happ.'],
    'rs retry' => ['en' => 'Update failed. Using the last verified list.', 'ru' => 'Обновить не удалось. Используется последняя проверенная версия.'],
    'rs missing node' => ['en' => 'Node missing. When enabled, this rule blocks matching traffic. Restore the node or choose another exit.', 'ru' => 'Нода отсутствует. При включённом правиле трафик по нему блокируется. Верните ноду или выберите другой выход.'],
    'rs skip' => ['en' => 'Skip', 'ru' => 'Пропустить'],
    'rs save' => ['en' => 'Save', 'ru' => 'Сохранить'],
    'rs rename' => ['en' => 'Rename', 'ru' => 'Переименовать'],
    'rs other' => ['en' => 'Other interval', 'ru' => 'Другой интервал'],
    'config pending' => ['en' => 'Awaiting validation. The active configuration is unchanged.', 'ru' => 'Ожидает проверки. Активная конфигурация не изменена.'],
    'restore rejected' => ['en' => 'Backup validation failed. Nothing changed. Check the services and certificates.', 'ru' => 'Проверка резервной копии не пройдена. Ничего не изменено. Проверьте службы и сертификаты.'],
    'restore reverted' => ['en' => 'Import failed. Previous settings restored.', 'ru' => 'Импорт прерван. Прежние настройки восстановлены.'],
    'restore incomplete' => ['en' => 'Import failed. Rollback incomplete. Check server logs.', 'ru' => 'Импорт прерван. Откат не завершён. Проверьте журналы сервера.'],
    'warp power failed' => ['en' => 'Could not change WARP state', 'ru' => 'Не удалось переключить WARP'],
    'warp disabled' => ['en' => 'WARP is disabled. Its routes are blocked.', 'ru' => 'WARP выключен. Трафик через него заблокирован.'],
    'warp starting' => ['en' => 'Starting WARP…', 'ru' => 'Запуск WARP…'],
    'warp busy' => ['en' => 'Registration already in progress', 'ru' => 'Регистрация уже идёт'],
    'warp register' => ['en' => 'Registering', 'ru' => 'Регистрация'],
    'warp switch' => ['en' => 'Starting tunnel', 'ru' => 'Запуск туннеля'],
    'warp probe' => ['en' => 'Checking tunnel and SOCKS', 'ru' => 'Проверка туннеля и SOCKS'],
    'warp failed' => ['en' => 'Registration failed.', 'ru' => 'Ошибка перерегистрации.'],
    'warp socks failed' => ['en' => 'New profile failed the SOCKS check.', 'ru' => 'Новый профиль не прошёл проверку SOCKS.'],
    'warp restored' => ['en' => 'Previous profile restored.', 'ru' => 'Возвращён прежний профиль.'],
    'warp rollback failed' => ['en' => 'Previous profile unavailable.', 'ru' => 'Не удалось запустить прежний профиль.'],
    'warp check' => ['en' => 'Check WARP', 'ru' => 'Проверить WARP'],
    'warp stale' => ['en' => 'No recent check', 'ru' => 'Нет свежей проверки'],
    'warp inactive' => ['en' => 'Cloudflare did not confirm WARP', 'ru' => 'Cloudflare не подтвердил WARP'],
    'warp profile' => ['en' => 'Could not start the IPv4 profile', 'ru' => 'Не удалось запустить профиль IPv4'],
    'warp route' => ['en' => 'Missing tunnel address or IPv4 route', 'ru' => 'Нет адреса туннеля или маршрута IPv4'],
    'warp handshake' => ['en' => 'No WireGuard handshake. Retrying.', 'ru' => 'Нет ответа WireGuard. Повторяю подключение.'],
    'warp dns' => ['en' => 'WARP DNS lookup failed. Retrying.', 'ru' => 'DNS через WARP не разрешил домен. Повторяю проверку.'],
    'warp egress' => ['en' => 'Tunnel up, WARP exit not confirmed', 'ru' => 'Туннель поднят, выход WARP не подтверждён'],
    'warp proxy' => ['en' => 'SOCKS unavailable', 'ru' => 'SOCKS недоступен'],
    'warp domain' => ['en' => 'IP check passed, domain check failed', 'ru' => 'По IP работает, по домену ошибка'],
    'warp trace' => ['en' => 'No WARP confirmation via SOCKS', 'ru' => 'Через SOCKS нет подтверждения WARP'],
    'exit global' => ['en' => 'Default exit', 'ru' => 'Общий выход'],
    'exit destinations' => ['en' => 'Domains and subnets', 'ru' => 'Домены и подсети'],
    'exit priority' => ['en' => 'Blocks → destination → Ruleset lists → app → user → default. No automatic fallback.', 'ru' => 'Блокировки → домен или подсеть → списки Ruleset → приложение → пользователь → общий выход. Автоматического обхода нет.'],
    'exit nodes' => ['en' => 'Exit nodes', 'ru' => 'Выходные ноды'],
    'exit https' => ['en' => 'Set up a domain and HTTPS certificate in Settings first.', 'ru' => 'Сначала настройте домен и HTTPS-сертификат в настройках.'],
    'exit local' => ['en' => 'Add nodes in Vless → Exit nodes. Never send keys in chat.', 'ru' => 'Добавление через Vless → Выходные ноды. Не отправляйте ключи в чат.'],
    'exit enter' => ['en' => 'Enter domains, IPs or subnets separated by commas.', 'ru' => 'Введите домены, IP или подсети через запятую.'],
    'exit invalid' => ['en' => 'Invalid or duplicate destination. No changes applied.', 'ru' => 'Некорректный адрес или повтор. Изменения не применены.'],
    'load widget' => ['en' => 'Widget', 'ru' => 'Виджет'],
    'widget off' => ['en' => 'html widgets are disabled by telegram', 'ru' => 'Telegram отключил HTML-виджеты'],
    'server load' => ['en' => 'Server load', 'ru' => 'Нагрузка сервера'],
    'changing port' => ['en' => 'Applying port settings…', 'ru' => 'Применяю настройки порта…'],
    'port off' => ['en' => 'off', 'ru' => 'выключено'],
    'pac search' => ['en' => 'Search', 'ru' => 'Поиск'],
    'pac phrase' => ['en' => 'Enter search phrase', 'ru' => 'Введите фразу для поиска'],
    'pac reset' => ['en' => 'Reset', 'ru' => 'Сбросить'],
    'exit user' => ['en' => 'Server exit', 'ru' => 'Выход с сервера'],
    'exit default' => ['en' => 'Default', 'ru' => 'Общий'],
    'exit direct' => ['en' => 'direct', 'ru' => 'напрямую'],
    'oc reset failed' => ['en' => 'OpenConnect counters unavailable. Counters were not reset.', 'ru' => 'Нет свежих данных OpenConnect. Сброс не выполнен.'],
    'reset failed' => ['en' => 'Xray counters unavailable. Counters were not reset.', 'ru' => 'Нет свежих данных Xray. Сброс не выполнен.'],
    'cdn'                  => [
        'en' => 'CDN',
        'ru' => 'CDN',
    ],
    'dnstt'                => [
        'en' => 'DNSTT',
        'ru' => 'DNSTT',
    ],
    'nip.io'               => [
        'en' => 'nip.io domain',
        'ru' => 'домен nip.io',
    ],
    'RLTY'                 => [
        'en' => 'Reality',
        'ru' => 'Reality',
    ],
    'singbox'              => [
        'en' => 'sing-box',
        'ru' => 'sing-box',
    ],
    'WS'                   => [
        'en' => 'WebSocket',
        'ru' => 'WebSocket',
    ],
    'XHTTP'                => [
        'en' => 'XHTTP',
        'ru' => 'XHTTP',
    ],
    'allowed clients'      => [
        'en' => 'allowed clients',
        'ru' => 'разрешённые клиенты',
    ],
    'adguard allowed list' => ['en' => 'Allowed networks and clients', 'ru' => 'Разрешённые сети и клиенты'],
    'adguard unknown client' => ['en' => 'Unknown client', 'ru' => 'Неизвестный клиент'],
    'without ClientID' => ['en' => 'Without ClientID', 'ru' => 'Без ClientID'],
    'with ClientID' => ['en' => 'With ClientID', 'ru' => 'С ClientID'],
    'certificate for new name' => [
        'en' => 'Checking the certificate for the new subdomain…',
        'ru' => 'Проверяю сертификат для нового поддомена…',
    ],
    'adguard client required' => [
        'en' => 'Outside the allowed networks, use an allowed ClientID.',
        'ru' => 'Вне разрешённых сетей нужен ClientID из списка разрешённых.',
    ],
    'new subscription link' => [
        'en' => 'new subscription link',
        'ru' => 'новая ссылка подписки',
    ],
    'days'                 => [
        'en' => 'days',
        'ru' => 'дней',
    ],
    'secrets'              => [
        'en' => 'secrets',
        'ru' => 'секреты',
    ],
    'happ routing'         => [
        'en' => 'Happ routing',
        'ru' => 'Маршруты Happ',
    ],
    'warp'             => [
        'en' => 'Warp',
        'ru' => 'Warp',
    ],
    'ad_title'             => [
        'en' => 'AdGuard',
        'ru' => 'AdGuard',
    ],
    'config'               => [
        'en' => 'Settings',
        'ru' => 'настройки',
    ],
    'pac'                  => [
        'en' => 'PAC',
        'ru' => 'PAC',
    ],
    'back'                 => [
        'en' => 'back',
        'ru' => 'назад',
    ],
    'import'               => [
        'en' => 'restore',
        'ru' => 'восстановить',
    ],
    'export'               => [
        'en' => 'backup',
        'ru' => 'бэкап',
    ],
    'delete'               => [
        'en' => 'delete',
        'ru' => 'удалить',
    ],
    'add'                  => [
        'en' => 'add',
        'ru' => 'добавить',
    ],
    'admin'                => [
        'en' => 'admin',
        'ru' => 'админа',
    ],
    'add peer'             => [
        'en' => 'add peer',
        'ru' => 'добавить клиента',
    ],
    'rename'               => [
        'en' => 'rename',
        'ru' => 'переименовать',
    ],
    'install domain'       => [
        'en' => 'install domain',
        'ru' => 'установить домен',
    ],
    'renew SSL'            => [
        'en' => 'renew SSL',
        'ru' => 'обновить SSL',
    ],
    'delete SSL'           => [
        'en' => 'delete SSL',
        'ru' => 'удалить SSL',
    ],
    'Letsencrypt SSL'      => [
        'en' => 'Letsencrypt SSL',
        'ru' => 'Letsencrypt SSL',
    ],
    'Self SSL'             => [
        'en' => 'Self SSL',
        'ru' => 'Собственный SSL',
    ],
    'change password'      => [
        'en' => 'change password',
        'ru' => 'изменить пароль',
    ],
    'reset settings'       => [
        'en' => 'reset settings',
        'ru' => 'сбросить настройки',
    ],
    'add upstream'         => [
        'en' => 'add upstream',
        'ru' => 'добавить DNS',
    ],
    'check DNS'            => [
        'en' => 'check DNS',
        'ru' => 'проверить DNS',
    ],
    'lang'                 => [
        'en' => 'language',
        'ru' => 'язык интерфейса',
    ],
    'domain explain'       => [
        'en' => 'Some clients need a valid certificate (for example, DoH in Windows 11): this needs a domain',
        'ru' => 'Некоторым клиентам нужен валидный сертификат (например, DoH в Windows 11): для этого нужен домен',
    ],
    'on'  => [
        'en' => '🟢',
        'ru' => '🟢',
    ],
    'off'  => [
        'en' => '🔴',
        'ru' => '🔴',
    ],
    'waiting' => ['en' => '🟡', 'ru' => '🟡'],
    'vless first user' => ['en' => 'Add the first user to start VLESS.', 'ru' => 'Для запуска VLESS добавьте первого пользователя.'],
    'vless unavailable' => ['en' => 'VLESS is not responding.', 'ru' => 'VLESS не отвечает.'],
    'oc password first' => ['en' => 'Set the OpenConnect password first.', 'ru' => 'Сначала задайте пароль OpenConnect.'],
    'oc credentials needed' => ['en' => 'Set a password and a link secret.', 'ru' => 'Задайте пароль и секретное слово для ссылки.'],
    'oc secret needed' => ['en' => 'Set the link secret.', 'ru' => 'Задайте секретное слово для ссылки.'],
    'oc domain needed' => ['en' => 'Set the main domain in Settings.', 'ru' => 'Укажите основной домен в настройках.'],
    'oc cert needed' => ['en' => 'OpenConnect needs a TLS certificate.', 'ru' => 'Для OpenConnect нужен TLS-сертификат.'],
    'oc first user' => ['en' => 'Add the first user to start OpenConnect.', 'ru' => 'Для запуска OpenConnect добавьте первого пользователя.'],
    'oc unavailable' => ['en' => 'not responding', 'ru' => 'не отвечает'],
    'backup'  => [
        'en' => 'auto backup',
        'ru' => 'автобэкап',
    ],
    'logs'  => [
        'en' => 'logs',
        'ru' => 'логи',
    ],
    'log rotation' => [
        'en' => 'daily or over 50 MiB, up to 7 rotated copies',
        'ru' => 'ежедневно или свыше 50 МиБ, до 7 архивных копий',
    ],
    'empty log' => [
        'en' => 'The log is empty',
        'ru' => 'Журнал пуст',
    ],
    'log lines cleared' => [
        'en' => 'Log lines cleared',
        'ru' => 'Очищено строк',
    ],
    'dns check failed' => [
        'en' => 'DNS check failed. No response received.',
        'ru' => 'Проверка DNS не удалась. Ответ не получен.',
    ],
    'dnstt key unavailable' => [
        'en' => 'The DNSTT public key is unavailable. Check the DNSTT container.',
        'ru' => 'Публичный ключ DNSTT недоступен. Проверьте контейнер DNSTT.',
    ],
    'profile disabled' => [
        'en' => 'Profile disabled. Links will work when you enable it.',
        'ru' => 'Профиль выключен. Ссылки заработают после включения.',
    ],
    'xray'  => [
        'en' => 'Vless',
        'ru' => 'Vless',
    ],
    'clash'  => [
        'en' => 'mihomo',
        'ru' => 'mihomo',
    ],
    'changeFakeDomain'  => [
        'en' => 'changeFakeDomain',
        'ru' => 'фейковый домен',
    ],
    'selfFakeDomain'  => [
        'en' => 'steal from yourself',
        'ru' => 'маскироваться под себя',
    ],
    'page'  => [
        'en' => 'pagination',
        'ru' => 'пагинация',
    ],
    'ocserv'  => [
        'en' => 'OpenConnect',
        'ru' => 'OpenConnect',
    ],
    'change secret'  => [
        'en' => 'change secret',
        'ru' => 'секретное слово',
    ],
    'download'  => [
        'en' => 'download',
        'ru' => 'скачать',
    ],
    'update bot'  => [
        'en' => 'update bot',
        'ru' => 'обновить бота',
    ],
    'third party browser'  => [
        'en' => 'third party browser',
        'ru' => 'сторонний браузер',
    ],
    'fake html'  => [
        'en' => 'fake html',
        'ru' => 'фейк заглушка',
    ],
    'success'  => [
        'en' => 'success',
        'ru' => 'сохранено',
    ],
    'error'  => [
        'en' => 'error',
        'ru' => 'ошибка',
    ],
    'save'  => [
        'en' => 'save',
        'ru' => 'сохранить',
    ],
    'copy'  => [
        'en' => 'copy',
        'ru' => 'копировать',
    ],
    'restart'  => [
        'en' => 'restart',
        'ru' => 'перезагрузка',
    ],
    'manage updates'  => [
        'en' => 'manage updates',
        'ru' => 'обновления',
    ],
    'sing-box new series' => [
        'en' => "🆕 New sing-box series %s.x\nStable release %s is available. You have %s installed.\nSwitching to a new series requires a manual change to the PHP image build.",
        'ru' => "🆕 Новая серия sing-box %s.x\nВышел стабильный релиз %s. Установлена версия %s.\nДля перехода нужно вручную изменить серию в настройках сборки образа PHP.",
    ],
    'images available' => [
        'en' => 'New versions on GitHub',
        'ru' => 'Новые версии на GitHub',
    ],
    'images unchanged' => [
        'en' => 'No version changes detected on the last check.',
        'ru' => 'Последняя проверка не выявила новых версий программ.',
    ],
    'images schedule' => [
        'en' => 'GitHub checks each image on Mondays at 02:23 UTC. It rebuilds images when a program, base image, Alpine package or build recipe changes. Manual builds and pushes to build files also trigger a full build.',
        'ru' => 'GitHub проверяет образы по понедельникам в 05:23 МСК. Образ пересобирается при изменении программы, базового образа, пакетов Alpine или параметров сборки. Ручной запуск и изменения файлов сборки запускают полную сборку.',
    ],
    'images daily' => [
        'en' => 'The server checks published versions every 24 hours. Only program version changes trigger a notification. Use this button to install all updates, including security fixes.',
        'ru' => 'Сервер сверяет версии каждые 24 часа. Бот уведомляет только о смене версии программы. Кнопка ниже устанавливает все обновления, включая исправления безопасности.',
    ],
    'images install' => [
        'en' => 'The VPN stays online during download. If the registry is unavailable, the server tries a local build. Changed images trigger a backup request and a brief restart. Settings and data are kept. Failed health checks after 5 minutes trigger rollback.',
        'ru' => 'Во время загрузки VPN работает. Если реестр недоступен, сервер пробует собрать образ локально. При изменениях бот запрашивает резервную копию и перезапускает контейнеры с сохранением данных. Если за 5 минут проверка не пройдёт, сервер вернёт прежние образы.',
    ],
    'update images'  => [
        'en' => 'update images',
        'ru' => 'обновить образы',
    ],
    'yes'  => [
        'en' => 'yes',
        'ru' => 'да',
    ],
    'routes'  => [
        'en' => 'routes',
        'ru' => 'маршруты',
    ],
    'delete all'  => [
        'en' => 'delete all',
        'ru' => 'удалить все',
    ],
    'reset stats'  => [
        'en' => 'reset stats',
        'ru' => 'сбросить трафик',
    ],
    'auto reset stats'  => [
        'en' => 'auto reset stats',
        'ru' => 'автосброс статистики',
    ],
    'ip limit'  => [
        'en' => 'ip limit',
        'ru' => 'лимит IP',
    ],
    'main outbound name: '  => [
        'en' => 'main outbound name: ',
        'ru' => 'основной outbound: ',
    ],
    'sing-box templates'  => [
        'en' => 'sing-box templates',
        'ru' => 'шаблоны sing-box',
    ],
    'mihomo templates'  => [
        'en' => 'mihomo templates',
        'ru' => 'шаблоны mihomo',
    ],
    'change subdomain'  => [
        'en' => 'change subdomain',
        'ru' => 'изменить поддомен',
    ],
    'set subdomain'  => [
        'en' => 'set subdomain',
        'ru' => 'задать поддомен',
    ],
    'set password'  => [
        'en' => 'set password',
        'ru' => 'задать пароль',
    ],
    'download pubkey'  => [
        'en' => 'download pubkey',
        'ru' => 'скачать публичный ключ',
    ],
    'Ports'  => [
        'en' => 'Ports',
        'ru' => 'порты',
    ],
    'IP ban'  => [
        'en' => 'IP ban',
        'ru' => 'бан IP',
    ],
    'autoscan'  => [
        'en' => 'autoscan',
        'ru' => 'автоскан',
    ],
    'autoblock'  => [
        'en' => 'autoblock',
        'ru' => 'автоблок',
    ],
    'notify'  => [
        'en' => 'notify',
        'ru' => 'уведомления',
    ],
    'ignorelist'  => [
        'en' => 'ignorelist',
        'ru' => 'игнор-лист',
    ],
    'blocklist'  => [
        'en' => 'blocklist',
        'ru' => 'блок-лист',
    ],
    'block'  => [
        'en' => 'block',
        'ru' => 'блокировать',
    ],
    'ignore'  => [
        'en' => 'ignore',
        'ru' => 'игнорировать',
    ],
    'routes block'  => [
        'en' => 'Block',
        'ru' => 'блокировка',
    ],
    'analyze'  => [
        'en' => 'analyze',
        'ru' => 'анализ',
    ],
    'all logs'  => [
        'en' => 'all logs',
        'ru' => 'все логи',
    ],
    'suspicious log'  => [
        'en' => 'suspicious log',
        'ru' => 'подозрительные',
    ],
    'clean'  => [
        'en' => 'clean',
        'ru' => 'очистить',
    ],
    'clean all'  => [
        'en' => 'clean all',
        'ru' => 'очистить всё',
    ],
    'telegram IPs'  => [
        'en' => 'telegram IPs',
        'ru' => 'IP Telegram',
    ],
    'gcore IPs'  => [
        'en' => 'gcore IPs',
        'ru' => 'IP Gcore',
    ],
    'cloudflare IPs'  => [
        'en' => 'cloudflare IPs',
        'ru' => 'IP Cloudflare',
    ],
    'auto update'  => [
        'en' => 'auto update',
        'ru' => 'автообновление',
    ],
    'enter camouflage key'  => [
        'en' => 'enter camouflage key',
        'ru' => 'введите секретное слово',
    ],
    'enter subdomain'  => [
        'en' => 'enter subdomain',
        'ru' => 'введите поддомен',
    ],
    'enter pass'  => [
        'en' => 'enter pass',
        'ru' => 'введите пароль',
    ],
    'enter password'  => [
        'en' => 'enter password',
        'ru' => 'введите пароль',
    ],
    'enter name'  => [
        'en' => 'enter name',
        'ru' => 'введите имя',
    ],
    'enter name:uuid [,name:uuid]'  => [
        'en' => 'enter name:uuid [,name:uuid]',
        'ru' => 'имя или имя:uuid, через запятую',
    ],
    'attach html'  => [
        'en' => 'attach html',
        'ru' => 'прикрепите .html-файл',
    ],
    'send the export file:'  => [
        'en' => 'send the export file:',
        'ru' => 'пришлите файл экспорта:',
    ],
    'backup password'  => [
        'en' => 'backup password',
        'ru' => 'пароль бэкапа',
    ],
    'prompt backup password'  => [
        'en' => 'backup password (8-128 characters; "-" removes it)',
        'ru' => 'пароль бэкапа (8–128 символов; "-" — убрать пароль)',
    ],
    'enter domain'  => [
        'en' => 'enter domain',
        'ru' => 'введите домен',
    ],
    'prompt selfssl'  => [
        'en' => 'send file with your certificate chain and private key <code>cat key.pem ca.pem cert.pem</code>',
        'ru' => 'пришлите файл с цепочкой сертификатов и закрытым ключом: <code>cat key.pem ca.pem cert.pem</code>',
    ],
    'send file with your certificate chain and private key'  => [
        'en' => 'send file with your certificate chain and private key',
        'ru' => 'файл с сертификатами и ключом',
    ],
    'enter key'  => [
        'en' => 'enter key',
        'ru' => 'введите ключ',
    ],
    'enter seconds and count ip'  => [
        'en' => 'enter seconds and count ip',
        'ru' => 'секунды:число_IP, например <code>60:2</code>; <code>0</code> — выключить',
    ],
    'enter seconds:count_ip'  => [
        'en' => 'enter seconds:count_ip',
        'ru' => 'секунды:число_IP, например 60:2',
    ],
    'enter domain for link'  => [
        'en' => 'enter domain for link',
        'ru' => 'домен для ссылок',
    ],
    'enter limit on page'  => [
        'en' => 'enter limit on page',
        'ru' => 'строк на странице (1–100)',
    ],
    'prompt checkdns'  => [
        'en' => 'enter dns address
Plain DNS:
<code>example.org 94.140.14.14</code>
DNS-over-TLS:
<code>example.org tls://dns.adguard.com</code>
DNS-over-TLS with IP:
<code>example.org tls://dns.adguard.com 94.140.14.14</code>
DNS-over-HTTPS with HTTP/2:
<code>example.org https://dns.adguard.com/dns-query</code>
DNS-over-HTTPS forcing HTTP/3 only:
<code>example.org h3://dns.google/dns-query</code>
DNS-over-HTTPS with IP:
<code>example.org https://dns.adguard.com/dns-query 94.140.14.14</code>',
        'ru' => 'введите домен и адрес DNS-сервера
Обычный DNS:
<code>example.org 94.140.14.14</code>
DNS-over-TLS:
<code>example.org tls://dns.adguard.com</code>
DNS-over-TLS с IP:
<code>example.org tls://dns.adguard.com 94.140.14.14</code>
DNS-over-HTTPS с HTTP/2:
<code>example.org https://dns.adguard.com/dns-query</code>
DNS-over-HTTPS только по HTTP/3:
<code>example.org h3://dns.google/dns-query</code>
DNS-over-HTTPS с IP:
<code>example.org https://dns.adguard.com/dns-query 94.140.14.14</code>',
    ],
    'enter command'  => [
        'en' => 'enter command',
        'ru' => 'домен и адрес DNS',
    ],
    'enter address upstream'  => [
        'en' => 'enter address upstream',
        'ru' => 'адрес DNS-сервера, например <code>8.8.8.8</code>, <code>tls://dns.quad9.net</code> или <code>https://dns.google/dns-query</code>',
    ],
    'prompt rulesset'  => [
        'en' => 'Or use the old format <code>outbound[:behavior]:time:URL</code>.',
        'ru' => 'Можно отправить и строку прежнего формата <code>outbound[:behavior]:время:URL</code>.',
    ],
    'list separated by commas'  => [
        'en' => 'list separated by commas',
        'ru' => 'список через запятую, например <code>example.com, 1.2.3.4</code>',
    ],
    'prompt bridge'  => [
        'en' => 'Enter the outgoing IP of the mirror as seen by this server. If you enter IPv6, the bot will ask for the mirror’s public IPv4 next. Send "-" to remove the mirror.',
        'ru' => 'Введите исходящий IP моста, который видит основной сервер. Если это IPv6, бот дополнительно запросит публичный IPv4 моста. Для удаления отправьте «-».',
    ],
    'prompt bridge ipv4' => [
        'en' => 'Enter the public IPv4 address clients use to reach the mirror. Send "-" to cancel without saving.',
        'ru' => 'Введите публичный IPv4 моста, к которому подключаются клиенты. Отправьте «-», чтобы отменить без сохранения.',
    ],
    'mirror client ipv4' => ['en' => 'Client-facing IPv4', 'ru' => 'IPv4 для клиентов'],
    'nginx access pending' => [
        'en' => 'Nginx has not confirmed the IP rules. Previous exceptions may still apply. The bot retries every minute.',
        'ru' => 'Nginx не подтвердил применение правил IP. Старые исключения могут ещё действовать. Бот повторяет попытку раз в минуту.',
    ],
    'mirror refresh' => ['en' => 'Refresh status', 'ru' => 'Обновить статус'],
    'mirror needs ipv4' => [
        'en' => 'Profile updates that need the mirror’s IPv4 are paused. Open /mirror → bridge IP, enter the outgoing IP again and supply the public IPv4.',
        'ru' => 'Обновление профилей, которым нужен IPv4 моста, приостановлено. В /mirror → IP моста повторно введите исходящий адрес и укажите публичный IPv4.',
    ],
    'mirror not saved' => [
        'en' => 'Could not save the mirror settings. Check the current addresses and try again.',
        'ru' => 'Не удалось сохранить настройки моста. Проверьте текущие адреса и повторите попытку.',
    ],
    'mirror route' => [
        'en' => 'Client → mirror (IPv4) → this server (IPv4 or IPv6)',
        'ru' => 'Клиент → мост (IPv4) → этот сервер (IPv4 или IPv6)',
    ],
    'mirror setup' => [
        'en' => 'Download the script and run it on the mirror. Download it again and rerun it after a port or OpenConnect change.',
        'ru' => 'Скачайте скрипт и запустите на мосту. При смене портов или включении и отключении OpenConnect скачайте и запустите скрипт заново.',
    ],
    'mirror ipv6' => ['en' => 'use the main server’s IPv6 address', 'ru' => 'подставьте IPv6 основного сервера'],
    'mirror remove' => ['en' => 'remove forwarding', 'ru' => 'убрать переадресацию'],
    'mirror dns' => [
        'en' => 'Point the domain and relevant subdomains to the mirror’s IPv4 address. Use DNS only in Cloudflare. Restore DNS before removing the mirror.',
        'ru' => 'Направьте домен и нужные поддомены на IPv4 моста. В Cloudflare выберите DNS only. Перед удалением моста верните прежние DNS-записи.',
    ],
    'mirror effect' => [
        'en' => 'The bot adds the outgoing IP to the ignorelist, disables the VLESS IP limit and uses the mirror’s IPv4 in sing-box, Mihomo and Happ Auto. Refresh client subscriptions after changes.',
        'ru' => 'Бот добавит исходящий IP в исключения, отключит лимит IP в VLESS и подставит IPv4 моста в sing-box, Mihomo и Happ Авто. После изменений обновите подписки на устройствах.',
    ],
    'mirror invalid ip' => ['en' => 'Invalid IP address', 'ru' => 'Неверный IP-адрес'],
    'mirror missing ip' => ['en' => 'Check the server IP in .env', 'ru' => 'Проверьте IP сервера в .env'],
    'mirror unavailable' => ['en' => 'Could not send socat.sh', 'ru' => 'Не удалось отправить socat.sh'],
    'bridge IP'  => [
        'en' => 'bridge IP',
        'ru' => 'IP моста',
    ],
    'send the template file:'  => [
        'en' => 'Send the JSON file with the template name in the caption.',
        'ru' => 'Пришлите JSON-файл с именем шаблона в подписи.',
    ],
    'template name rules' => [
        'en' => 'Start with a letter or digit. Use up to 24 bytes of letters, digits, spaces or <code>. _ + -</code>. The name <code>origin</code> is reserved.',
        'ru' => 'Начните имя с буквы или цифры. Допустимы буквы, цифры, пробелы и <code>. _ + -</code>. Лимит — 24 байта. Имя <code>origin</code> зарезервировано.',
    ],
    'send time like 1 hour or 1 day etc'  => [
        'en' => 'send time like 1 hour or 1 day etc',
        'ru' => 'период, например <code>1 hour</code> или <code>1 day</code> (только на английском)',
    ],
    'send the template name'  => [
        'en' => 'send the template name',
        'ru' => 'введите имя шаблона',
    ],
    'send name'  => [
        'en' => 'send name',
        'ru' => 'введите тег outbound, например <code>proxy</code>',
    ],
    'prompt warp'  => [
        'en' => 'WARP gets a new account and keys (WARP traffic pauses during registration). Send:
• a WARP+ license key: WARP+ with this key
• <code>+</code>: keep the current WARP+ key (without a key: plain WARP)
• <code>-</code>: remove the WARP+ key, plain WARP',
        'ru' => 'WARP получит новый аккаунт и ключи (на время регистрации трафик через WARP приостановится). Отправьте:
• ключ лицензии WARP+ — WARP+ с этим ключом
• <code>+</code> — оставить текущий ключ WARP+ (если ключа нет — обычный WARP)
• <code>-</code> — удалить ключ WARP+, обычный WARP',
    ],
    'prompt happ routing'  => [
        'en' => 'Happ routing link (happ://routing/onadd/...): replaces the current one, the profile is named MYrouting; "-" removes it',
        'ru' => 'ссылка маршрутизации Happ (happ://routing/onadd/...): заменяет текущую, профиль называется MYrouting; "-" — убрать',
    ],
    'enter like: start / period'  => [
        'en' => 'enter like: start / period',
        'ru' => 'начало / период, например <code>now / 12 hours</code> или <code>tomorrow 03:00 / 1 day</code> (только на английском)',
    ],
    'enter like: now / 12 hours'  => [
        'en' => 'enter like: now / 12 hours',
        'ru' => 'например now / 12 hours',
    ],
    'Menu'  => [
        'en' => 'Menu',
        'ru' => 'Меню',
    ],
    'block list'  => [
        'en' => 'block list',
        'ru' => 'блокировка',
    ],
    'IP & Logs'  => [
        'en' => 'IP & Logs',
        'ru' => 'IP и логи',
    ],
    'Mirror'  => [
        'en' => 'Mirror',
        'ru' => 'Зеркало',
    ],
    'sing templates'  => [
        'en' => 'sing templates',
        'ru' => 'шаблоны sing-box',
    ],
    'clash templates'  => [
        'en' => 'mihomo templates',
        'ru' => 'шаблоны mihomo',
    ],
    'Language'  => [
        'en' => 'Language',
        'ru' => 'Язык',
    ],
    'warp+ / re-registration'  => [
        'en' => 'warp+ / re-registration',
        'ru' => 'warp+ / Перерегистрация',
    ],
    'web panel'  => [
        'en' => 'web panel',
        'ru' => 'веб-панель',
    ],
    'changelog'  => [
        'en' => 'changelog',
        'ru' => 'список изменений',
    ],
    'origin'  => [
        'en' => 'origin',
        'ru' => 'базовый',
    ],
    'default'  => [
        'en' => 'default',
        'ru' => 'по умолчанию',
    ],
    'rulesset'  => [
        'en' => 'Ruleset',
        'ru' => 'наборы правил',
    ],
    'subscription certificate required' => [
        'en' => 'To enable subscriptions and QR codes, configure a domain and SSL certificate in Settings.',
        'ru' => 'Чтобы получить подписки и QR-код, настройте домен и SSL-сертификат в настройках.',
    ],
    'new vless link' => ['en' => 'new VLESS link', 'ru' => 'новая ссылка VLESS'],
    'qr singbox'  => [
        'en' => 'qr singbox',
        'ru' => 'QR sing-box',
    ],
    'ph: enter address upstream'  => [
        'en' => 'enter address upstream',
        'ru' => 'адрес DNS-сервера',
    ],
    'ph: list separated by commas'  => [
        'en' => 'list separated by commas',
        'ru' => 'список через запятую',
    ],
    'ph: send time like 1 hour or 1 day etc'  => [
        'en' => 'send time like 1 hour or 1 day etc',
        'ru' => 'например 1 hour или 1 day',
    ],
    'ph: send name'  => [
        'en' => 'send name',
        'ru' => 'тег outbound',
    ],
    'clean logs'  => [
        'en' => 'clean logs',
        'ru' => 'очистить логи',
    ],
    'state on'  => [
        'en' => 'on',
        'ru' => 'вкл',
    ],
    'state off'  => [
        'en' => 'off',
        'ru' => 'выкл',
    ],
    'enter id / name'  => [
        'en' => 'enter id / name, like <code>123456789 / Pete</code>',
        'ru' => 'id / имя, например <code>123456789 / Петя</code>',
    ],
    'ph: enter id / name'  => [
        'en' => 'id / name',
        'ru' => 'id / имя',
    ],
    'admin card'  => [
        'en' => 'admin',
        'ru' => 'админ',
    ],
    'name'  => [
        'en' => 'name',
        'ru' => 'имя',
    ],
    'main admin: cannot be removed'  => [
        'en' => 'main admin: cannot be removed',
        'ru' => 'главный админ: удалить нельзя',
    ],
];

if (file_exists(__DIR__ . '/i18n.override.php')) {
    include __DIR__ . '/i18n.override.php';
}
