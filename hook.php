<?php

function plugin_assetmgrstatus_schema(): bool
{
    global $DB;

    $charset   = DBConnection::getDefaultCharset();
    $collation = DBConnection::getDefaultCollation();
    $sign      = DBConnection::getDefaultPrimaryKeySignOption();

    // -------------------------------------------------------
    // 1. records — registro de manutenção por ativo
    // -------------------------------------------------------
    if (!$DB->tableExists('glpi_plugin_assetmgrstatus_records')) {
        $DB->doQuery("
            CREATE TABLE `glpi_plugin_assetmgrstatus_records` (
                `id`                    INT {$sign} NOT NULL AUTO_INCREMENT,
                `items_id`              INT {$sign} NOT NULL DEFAULT '0',
                `itemtype`              VARCHAR(100) NOT NULL DEFAULT '',
                `am_status`             VARCHAR(50)  NOT NULL DEFAULT 'estoque',
                `reason`                LONGTEXT     DEFAULT NULL,
                `components`            LONGTEXT     DEFAULT NULL,
                `expected_return_date`  DATE         DEFAULT NULL,
                `users_id_tech`         INT {$sign} NOT NULL DEFAULT '0',
                `users_id`              INT {$sign} NOT NULL DEFAULT '0',
                `transfer_status`       VARCHAR(50)  DEFAULT NULL,
                `transfers_id`          INT {$sign} DEFAULT NULL,
                `date_mod`              DATETIME     DEFAULT NULL,
                `date_creation`         DATETIME     DEFAULT NULL,
                PRIMARY KEY (`id`),
                KEY `items_id`  (`items_id`),
                KEY `itemtype`  (`itemtype`),
                KEY `am_status` (`am_status`),
                KEY `itemtype_items` (`itemtype`,`items_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET={$charset} COLLATE={$collation}
        ") or die($DB->error());
    } else {
        // Colunas adicionadas após a primeira versão (instalações antigas)
        plugin_assetmgrstatus_add_columns('glpi_plugin_assetmgrstatus_records', [
            'expected_return_date' => "ALTER TABLE `glpi_plugin_assetmgrstatus_records` ADD COLUMN `expected_return_date` DATE DEFAULT NULL AFTER `components`",
            'transfer_status'      => "ALTER TABLE `glpi_plugin_assetmgrstatus_records` ADD COLUMN `transfer_status` VARCHAR(50) DEFAULT NULL AFTER `users_id`",
            'transfers_id'         => "ALTER TABLE `glpi_plugin_assetmgrstatus_records` ADD COLUMN `transfers_id` INT {$sign} DEFAULT NULL AFTER `transfer_status`",
        ]);
    }

    // -------------------------------------------------------
    // 2. histories — histórico de alterações por ativo
    // -------------------------------------------------------
    if (!$DB->tableExists('glpi_plugin_assetmgrstatus_histories')) {
        $DB->doQuery("
            CREATE TABLE `glpi_plugin_assetmgrstatus_histories` (
                `id`                 INT {$sign} NOT NULL AUTO_INCREMENT,
                `items_id`           INT {$sign} NOT NULL DEFAULT '0',
                `itemtype`           VARCHAR(100) NOT NULL DEFAULT '',
                `item_name`          VARCHAR(255) NOT NULL DEFAULT '',
                `status_old`         VARCHAR(50)  DEFAULT NULL,
                `status_new`         VARCHAR(50)  NOT NULL DEFAULT '',
                `record_type`        VARCHAR(50)  NOT NULL DEFAULT 'status_change',
                `reason`             LONGTEXT     DEFAULT NULL,
                `components`         LONGTEXT     DEFAULT NULL,
                `prev_reason`        LONGTEXT     DEFAULT NULL,
                `prev_components`    LONGTEXT     DEFAULT NULL,
                `is_undone`          TINYINT      NOT NULL DEFAULT 0,
                `photos`             LONGTEXT     DEFAULT NULL,
                `action_description` LONGTEXT     DEFAULT NULL,
                `action_date`        DATE         DEFAULT NULL,
                `users_id`           INT {$sign} NOT NULL DEFAULT '0',
                `date_creation`      DATETIME     DEFAULT NULL,
                PRIMARY KEY (`id`),
                KEY `items_id` (`items_id`),
                KEY `itemtype` (`itemtype`),
                KEY `record_type` (`record_type`),
                KEY `hist_comp` (`items_id`,`itemtype`,`record_type`,`date_creation`)
            ) ENGINE=InnoDB DEFAULT CHARSET={$charset} COLLATE={$collation}
        ") or die($DB->error());
    } else {
        plugin_assetmgrstatus_add_columns('glpi_plugin_assetmgrstatus_histories', [
            'tralla_cards_id' => "ALTER TABLE `glpi_plugin_assetmgrstatus_histories` ADD COLUMN `tralla_cards_id` INT {$sign} NOT NULL DEFAULT '0'",
            'record_type'        => "ALTER TABLE `glpi_plugin_assetmgrstatus_histories` ADD COLUMN `record_type` VARCHAR(50) NOT NULL DEFAULT 'status_change' AFTER `status_new`",
            'action_description' => "ALTER TABLE `glpi_plugin_assetmgrstatus_histories` ADD COLUMN `action_description` LONGTEXT DEFAULT NULL AFTER `record_type`",
            'action_date'        => "ALTER TABLE `glpi_plugin_assetmgrstatus_histories` ADD COLUMN `action_date` DATE DEFAULT NULL AFTER `action_description`",
            'prev_reason'        => "ALTER TABLE `glpi_plugin_assetmgrstatus_histories` ADD COLUMN `prev_reason` LONGTEXT DEFAULT NULL AFTER `components`",
            'prev_components'    => "ALTER TABLE `glpi_plugin_assetmgrstatus_histories` ADD COLUMN `prev_components` LONGTEXT DEFAULT NULL AFTER `prev_reason`",
            'is_undone'          => "ALTER TABLE `glpi_plugin_assetmgrstatus_histories` ADD COLUMN `is_undone` TINYINT NOT NULL DEFAULT 0 AFTER `prev_components`",
        ]);
    }

    // -------------------------------------------------------
    // 3. transfers — transferências entre URE/escolas
    // -------------------------------------------------------
    if (!$DB->tableExists('glpi_plugin_assetmgrstatus_transfers')) {
        $DB->doQuery("
            CREATE TABLE `glpi_plugin_assetmgrstatus_transfers` (
                `id`                         INT {$sign} NOT NULL AUTO_INCREMENT,
                `entity_dest`                INT {$sign} NOT NULL DEFAULT '0',
                `reason`                     LONGTEXT     DEFAULT NULL,
                `status`                     VARCHAR(50)  NOT NULL DEFAULT 'pendente',
                `users_id_created`           INT {$sign} NOT NULL DEFAULT '0',
                `users_id_tech`              INT {$sign} NOT NULL DEFAULT '0',
                `tickets_id`                 INT {$sign} NOT NULL DEFAULT '0',
                `date_pending`               DATETIME     DEFAULT NULL,
                `date_creation`              DATETIME     DEFAULT NULL,
                `date_manutencao`            DATETIME     DEFAULT NULL,
                `date_pronto`                DATETIME     DEFAULT NULL,
                `date_finalizado`            DATETIME     DEFAULT NULL,
                `date_cancelado`             DATETIME     DEFAULT NULL,
                `assinatura_document_type`   VARCHAR(10)  DEFAULT NULL,
                `assinatura_document`        VARCHAR(20)  DEFAULT NULL,
                `assinatura_nome`            VARCHAR(255) DEFAULT NULL,
                `assinatura_data`            DATETIME     DEFAULT NULL,
                `assinatura_user_id`         INT {$sign} DEFAULT NULL,
                `assinatura_ip`              VARCHAR(45)  DEFAULT NULL,
                `assinatura_image`           LONGTEXT     DEFAULT NULL,
                `assinatura_tecnico_document_type` VARCHAR(10) DEFAULT NULL,
                `assinatura_tecnico_document` VARCHAR(20) DEFAULT NULL,
                `assinatura_tecnico_nome`    VARCHAR(255) DEFAULT NULL,
                `assinatura_tecnico_data`    DATETIME     DEFAULT NULL,
                `assinatura_tecnico_user_id` INT {$sign} DEFAULT NULL,
                `assinatura_tecnico_ip`      VARCHAR(45)  DEFAULT NULL,
                `assinatura_tecnico_image`   LONGTEXT     DEFAULT NULL,
                PRIMARY KEY (`id`),
                KEY `status` (`status`),
                KEY `entity_dest` (`entity_dest`),
                KEY `tickets_id` (`tickets_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET={$charset} COLLATE={$collation}
        ") or die($DB->error());
    } else {
        plugin_assetmgrstatus_add_columns('glpi_plugin_assetmgrstatus_transfers', [
            'tickets_id'                  => "ALTER TABLE `glpi_plugin_assetmgrstatus_transfers` ADD COLUMN `tickets_id` INT {$sign} NOT NULL DEFAULT '0' AFTER `users_id_tech`",
            'date_cancelado'              => "ALTER TABLE `glpi_plugin_assetmgrstatus_transfers` ADD COLUMN `date_cancelado` DATETIME DEFAULT NULL AFTER `date_finalizado`",
            'assinatura_document_type'    => "ALTER TABLE `glpi_plugin_assetmgrstatus_transfers` ADD COLUMN `assinatura_document_type` VARCHAR(10) DEFAULT NULL AFTER `date_cancelado`",
            'assinatura_document'         => "ALTER TABLE `glpi_plugin_assetmgrstatus_transfers` ADD COLUMN `assinatura_document` VARCHAR(20) DEFAULT NULL AFTER `assinatura_document_type`",
            'assinatura_nome'             => "ALTER TABLE `glpi_plugin_assetmgrstatus_transfers` ADD COLUMN `assinatura_nome` VARCHAR(255) DEFAULT NULL AFTER `assinatura_document`",
            'assinatura_data'             => "ALTER TABLE `glpi_plugin_assetmgrstatus_transfers` ADD COLUMN `assinatura_data` DATETIME DEFAULT NULL AFTER `assinatura_nome`",
            'assinatura_user_id'          => "ALTER TABLE `glpi_plugin_assetmgrstatus_transfers` ADD COLUMN `assinatura_user_id` INT {$sign} DEFAULT NULL AFTER `assinatura_data`",
            'assinatura_ip'               => "ALTER TABLE `glpi_plugin_assetmgrstatus_transfers` ADD COLUMN `assinatura_ip` VARCHAR(45) DEFAULT NULL AFTER `assinatura_user_id`",
            'assinatura_image'            => "ALTER TABLE `glpi_plugin_assetmgrstatus_transfers` ADD COLUMN `assinatura_image` LONGTEXT DEFAULT NULL AFTER `assinatura_ip`",
            'assinatura_tecnico_document_type' => "ALTER TABLE `glpi_plugin_assetmgrstatus_transfers` ADD COLUMN `assinatura_tecnico_document_type` VARCHAR(10) DEFAULT NULL AFTER `assinatura_image`",
            'assinatura_tecnico_document'      => "ALTER TABLE `glpi_plugin_assetmgrstatus_transfers` ADD COLUMN `assinatura_tecnico_document` VARCHAR(20) DEFAULT NULL AFTER `assinatura_tecnico_document_type`",
            'assinatura_tecnico_nome'          => "ALTER TABLE `glpi_plugin_assetmgrstatus_transfers` ADD COLUMN `assinatura_tecnico_nome` VARCHAR(255) DEFAULT NULL AFTER `assinatura_tecnico_document`",
            'assinatura_tecnico_data'          => "ALTER TABLE `glpi_plugin_assetmgrstatus_transfers` ADD COLUMN `assinatura_tecnico_data` DATETIME DEFAULT NULL AFTER `assinatura_tecnico_nome`",
            'assinatura_tecnico_user_id'       => "ALTER TABLE `glpi_plugin_assetmgrstatus_transfers` ADD COLUMN `assinatura_tecnico_user_id` INT {$sign} DEFAULT NULL AFTER `assinatura_tecnico_data`",
            'assinatura_tecnico_ip'            => "ALTER TABLE `glpi_plugin_assetmgrstatus_transfers` ADD COLUMN `assinatura_tecnico_ip` VARCHAR(45) DEFAULT NULL AFTER `assinatura_tecnico_user_id`",
            'assinatura_tecnico_image'         => "ALTER TABLE `glpi_plugin_assetmgrstatus_transfers` ADD COLUMN `assinatura_tecnico_image` LONGTEXT DEFAULT NULL AFTER `assinatura_tecnico_ip`",
        ]);
    }

    // -------------------------------------------------------
    // 4. transfer_items — itens de cada transferência
    // -------------------------------------------------------
    if (!$DB->tableExists('glpi_plugin_assetmgrstatus_transfer_items')) {
        $DB->doQuery("
            CREATE TABLE `glpi_plugin_assetmgrstatus_transfer_items` (
                `id`                 INT {$sign} NOT NULL AUTO_INCREMENT,
                `transfers_id`       INT {$sign} NOT NULL DEFAULT '0',
                `items_id`           INT {$sign} NOT NULL DEFAULT '0',
                `itemtype`           VARCHAR(100) NOT NULL DEFAULT '',
                `item_name`          VARCHAR(255) NOT NULL DEFAULT '',
                `origin_entity_id`   INT {$sign} NOT NULL DEFAULT '0',
                `origin_entity_name` VARCHAR(255) DEFAULT NULL,
                `final_status`       VARCHAR(50)  DEFAULT NULL,
                `final_reason`       LONGTEXT     DEFAULT NULL,
                `final_components`   LONGTEXT     DEFAULT NULL,
                `work_log`           LONGTEXT     DEFAULT NULL,
                `work_components`    LONGTEXT     DEFAULT NULL,
                `work_status`        VARCHAR(20)  NOT NULL DEFAULT 'pending',
                PRIMARY KEY (`id`),
                KEY `transfers_id` (`transfers_id`),
                KEY `items_id` (`items_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET={$charset} COLLATE={$collation}
        ") or die($DB->error());
    }

    // -------------------------------------------------------
    // 5. views — log de visualizações
    // -------------------------------------------------------
    if (!$DB->tableExists('glpi_plugin_assetmgrstatus_views')) {
        $DB->doQuery("
            CREATE TABLE `glpi_plugin_assetmgrstatus_views` (
                `id`            INT {$sign} NOT NULL AUTO_INCREMENT,
                `itemtype`      VARCHAR(100) NOT NULL DEFAULT '',
                `items_id`      INT {$sign} NOT NULL DEFAULT '0',
                `users_id`      INT {$sign} NOT NULL DEFAULT '0',
                `date_creation` DATETIME     DEFAULT NULL,
                PRIMARY KEY (`id`),
                KEY `items_id` (`items_id`),
                KEY `itemtype` (`itemtype`),
                KEY `users_id` (`users_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET={$charset} COLLATE={$collation}
        ") or die($DB->error());
    }

    // -------------------------------------------------------
    // 6. transfer_history — timeline de status das transferências
    // -------------------------------------------------------
    if (!$DB->tableExists('glpi_plugin_assetmgrstatus_transfer_history')) {
        $DB->doQuery("
            CREATE TABLE `glpi_plugin_assetmgrstatus_transfer_history` (
                `id`            INT {$sign} NOT NULL AUTO_INCREMENT,
                `transfers_id`  INT {$sign} NOT NULL DEFAULT '0',
                `status`        VARCHAR(50)  NOT NULL DEFAULT '',
                `users_id`      INT {$sign} NOT NULL DEFAULT '0',
                `note`          VARCHAR(255) DEFAULT NULL,
                `date_creation` DATETIME     DEFAULT NULL,
                PRIMARY KEY (`id`),
                KEY `transfers_id` (`transfers_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET={$charset} COLLATE={$collation}
        ") or die($DB->error());
    }

    // -------------------------------------------------------
    // 7. tecnicos — catálogo de assinaturas de técnicos (reuso no termo)
    // -------------------------------------------------------
    if (!$DB->tableExists('glpi_plugin_assetmgrstatus_tecnicos')) {
        $DB->doQuery("
            CREATE TABLE `glpi_plugin_assetmgrstatus_tecnicos` (
                `id`            INT {$sign} NOT NULL AUTO_INCREMENT,
                `name`          VARCHAR(255) NOT NULL DEFAULT '',
                `document_type` VARCHAR(10)  DEFAULT NULL,
                `document`      VARCHAR(20)  DEFAULT NULL,
                `image`         LONGTEXT     DEFAULT NULL,
                `users_id`      INT {$sign} NOT NULL DEFAULT '0',
                `is_active`     TINYINT      NOT NULL DEFAULT 1,
                `date_creation` DATETIME     DEFAULT NULL,
                `date_mod`      DATETIME     DEFAULT NULL,
                PRIMARY KEY (`id`),
                KEY `is_active` (`is_active`)
            ) ENGINE=InnoDB DEFAULT CHARSET={$charset} COLLATE={$collation}
        ") or die($DB->error());
    }

    // -------------------------------------------------------
    // 8. assinatura_history — histórico de edições de assinatura (mantém documento antigo)
    // -------------------------------------------------------
    if (!$DB->tableExists('glpi_plugin_assetmgrstatus_assinatura_history')) {
        $DB->doQuery("
            CREATE TABLE `glpi_plugin_assetmgrstatus_assinatura_history` (
                `id`                               INT {$sign} NOT NULL AUTO_INCREMENT,
                `transfers_id`                     INT {$sign} NOT NULL DEFAULT '0',
                `assinatura_document_type`         VARCHAR(10)  DEFAULT NULL,
                `assinatura_document`              VARCHAR(20)  DEFAULT NULL,
                `assinatura_nome`                  VARCHAR(255) DEFAULT NULL,
                `assinatura_data`                  DATETIME     DEFAULT NULL,
                `assinatura_user_id`               INT {$sign} DEFAULT NULL,
                `assinatura_ip`                    VARCHAR(45)  DEFAULT NULL,
                `assinatura_image`                 LONGTEXT     DEFAULT NULL,
                `assinatura_tecnico_document_type` VARCHAR(10)  DEFAULT NULL,
                `assinatura_tecnico_document`      VARCHAR(20)  DEFAULT NULL,
                `assinatura_tecnico_nome`          VARCHAR(255) DEFAULT NULL,
                `assinatura_tecnico_data`          DATETIME     DEFAULT NULL,
                `assinatura_tecnico_user_id`       INT {$sign} DEFAULT NULL,
                `assinatura_tecnico_ip`            VARCHAR(45)  DEFAULT NULL,
                `assinatura_tecnico_image`         LONGTEXT     DEFAULT NULL,
                `edit_user_id`                     INT {$sign} NOT NULL DEFAULT '0',
                `edit_ip`                          VARCHAR(45)  DEFAULT NULL,
                `date_creation`                    DATETIME     DEFAULT NULL,
                PRIMARY KEY (`id`),
                KEY `transfers_id` (`transfers_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET={$charset} COLLATE={$collation}
        ") or die($DB->error());
    }

    // -------------------------------------------------------
    // 9. user_filters — persiste filtro por entidade por usuário (ADMIN)
    // -------------------------------------------------------
    if (!$DB->tableExists('glpi_plugin_assetmgrstatus_user_filters')) {
        $DB->doQuery("
            CREATE TABLE `glpi_plugin_assetmgrstatus_user_filters` (
                `id`               INT {$sign} NOT NULL AUTO_INCREMENT,
                `users_id`         INT {$sign} NOT NULL,
                `entity_filter`    TEXT DEFAULT NULL,
                `entity_recursive` TINYINT NOT NULL DEFAULT 0,
                `date_creation`    DATETIME DEFAULT NULL,
                `date_mod`         DATETIME DEFAULT NULL,
                PRIMARY KEY (`id`),
                UNIQUE KEY `users_id` (`users_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET={$charset} COLLATE={$collation}
        ") or die($DB->error());
    }

    // -------------------------------------------------------
    // 10. página das escolas (Apps Script): configuração, logins, pedidos e log
    // -------------------------------------------------------
    $remote = [
        'settings' => "
            `url`              VARCHAR(255) NOT NULL DEFAULT '',
            `secret_encrypted` TEXT DEFAULT NULL,
            `client_id`        VARCHAR(255) NOT NULL DEFAULT '',
            `status_map`       TEXT DEFAULT NULL,
            `last_error`       VARCHAR(500) NOT NULL DEFAULT '',
            `date_sync`        TIMESTAMP NULL DEFAULT NULL,
            `date_push`        TIMESTAMP NULL DEFAULT NULL,
            PRIMARY KEY (`id`)",
        'logins' => "
            `entities_id` INT {$sign} NOT NULL DEFAULT '0',
            `cie`         VARCHAR(10)  NOT NULL DEFAULT '',
            `emails`      TEXT DEFAULT NULL,
            `salt`        VARCHAR(64)  NOT NULL DEFAULT '',
            `hash`        VARCHAR(128) NOT NULL DEFAULT '',
            `version`     VARCHAR(16)  NOT NULL DEFAULT '',
            `is_active`   TINYINT      NOT NULL DEFAULT 0,
            `pushed_sha`  VARCHAR(64)  NOT NULL DEFAULT '',
            `date_push`   TIMESTAMP NULL DEFAULT NULL,
            `date_mod`    TIMESTAMP NULL DEFAULT NULL,
            PRIMARY KEY (`id`),
            UNIQUE KEY `entities_id` (`entities_id`),
            UNIQUE KEY `cie` (`cie`)",
        'requests' => "
            `uuid`          CHAR(32)     NOT NULL,
            `entities_id`   INT {$sign}  NOT NULL DEFAULT '0',
            `itemtype`      VARCHAR(100) NOT NULL DEFAULT '',
            `items_id`      INT {$sign}  NOT NULL DEFAULT '0',
            `item_name`     VARCHAR(255) NOT NULL DEFAULT '',
            `base`          VARCHAR(24)  NOT NULL DEFAULT '',
            `status_from`   VARCHAR(50)  NOT NULL DEFAULT '',
            `status_to`     VARCHAR(50)  NOT NULL DEFAULT '',
            `reason`        TEXT DEFAULT NULL,
            `requester`     VARCHAR(255) NOT NULL DEFAULT '',
            `via`           VARCHAR(255) NOT NULL DEFAULT '',
            `state`         VARCHAR(20)  NOT NULL DEFAULT 'pending',
            `note`          VARCHAR(500) NOT NULL DEFAULT '',
            `users_id`      INT {$sign}  NOT NULL DEFAULT '0',
            `date_request`  TIMESTAMP NULL DEFAULT NULL,
            `date_creation` TIMESTAMP NULL DEFAULT NULL,
            `date_decision` TIMESTAMP NULL DEFAULT NULL,
            PRIMARY KEY (`id`),
            UNIQUE KEY `uuid` (`uuid`),
            KEY `state` (`state`),
            KEY `entities_id` (`entities_id`),
            KEY `items_id` (`items_id`)",
        'logs' => "
            `uuid`          CHAR(32) DEFAULT NULL,
            `type`          VARCHAR(20)  NOT NULL DEFAULT '',
            `message`       VARCHAR(500) NOT NULL DEFAULT '',
            `users_id`      INT {$sign}  NOT NULL DEFAULT '0',
            `date_creation` TIMESTAMP NULL DEFAULT NULL,
            PRIMARY KEY (`id`),
            UNIQUE KEY `uuid` (`uuid`),
            KEY `date_creation` (`date_creation`)",
    ];
    $remote['moves'] = "
            `uuid`            CHAR(32)     NOT NULL,
            `entities_id`     INT {$sign}  NOT NULL DEFAULT '0',
            `kind`            VARCHAR(10)  NOT NULL DEFAULT '',
            `reason`          TEXT DEFAULT NULL,
            `requester`       VARCHAR(255) NOT NULL DEFAULT '',
            `via`             VARCHAR(255) NOT NULL DEFAULT '',
            `state`           VARCHAR(20)  NOT NULL DEFAULT 'pending',
            `note`            VARCHAR(500) NOT NULL DEFAULT '',
            `users_id`        INT {$sign}  NOT NULL DEFAULT '0',
            `tralla_cards_id` INT {$sign}  NOT NULL DEFAULT '0',
            `report_to`       VARCHAR(1000) NOT NULL DEFAULT '',
            `report_error`    VARCHAR(500) NOT NULL DEFAULT '',
            `report_sent_at`  TIMESTAMP NULL DEFAULT NULL,
            `report_tried_at` TIMESTAMP NULL DEFAULT NULL,
            `date_request`    TIMESTAMP NULL DEFAULT NULL,
            `date_creation`   TIMESTAMP NULL DEFAULT NULL,
            `date_decision`   TIMESTAMP NULL DEFAULT NULL,
            PRIMARY KEY (`id`),
            UNIQUE KEY `uuid` (`uuid`),
            KEY `state` (`state`),
            KEY `entities_id` (`entities_id`)";
    $remote['checks'] = "
            `month`         CHAR(7)      NOT NULL DEFAULT '',
            `entities_id`   INT {$sign}  NOT NULL DEFAULT '0',
            `itemtype`      VARCHAR(100) NOT NULL DEFAULT '',
            `items_id`      INT {$sign}  NOT NULL DEFAULT '0',
            `requester`     VARCHAR(255) NOT NULL DEFAULT '',
            `date_creation` TIMESTAMP NULL DEFAULT NULL,
            PRIMARY KEY (`id`),
            UNIQUE KEY `month_item` (`month`, `itemtype`, `items_id`),
            KEY `entities_id` (`entities_id`)";
    $remote['idents'] = "
            `itemtype`    VARCHAR(100) NOT NULL DEFAULT '',
            `items_id`    INT {$sign}  NOT NULL DEFAULT '0',
            `entities_id` INT {$sign}  NOT NULL DEFAULT '0',
            `number`      INT {$sign}  NOT NULL DEFAULT '0',
            `date_mod`    TIMESTAMP NULL DEFAULT NULL,
            PRIMARY KEY (`id`),
            UNIQUE KEY `item` (`itemtype`, `items_id`),
            UNIQUE KEY `school_number` (`entities_id`, `number`)";
    $remote['move_items'] = "
            `moves_id`    INT {$sign}  NOT NULL DEFAULT '0',
            `itemtype`    VARCHAR(100) NOT NULL DEFAULT '',
            `items_id`    INT {$sign}  NOT NULL DEFAULT '0',
            `item_name`   VARCHAR(255) NOT NULL DEFAULT '',
            `serial`      VARCHAR(255) NOT NULL DEFAULT '',
            `category`    VARCHAR(255) NOT NULL DEFAULT '',
            `base`        VARCHAR(24)  NOT NULL DEFAULT '',
            `status`      VARCHAR(20)  NOT NULL DEFAULT 'waiting',
            `status_back` VARCHAR(50)  NOT NULL DEFAULT '',
            `date_back`   TIMESTAMP NULL DEFAULT NULL,
            PRIMARY KEY (`id`),
            KEY `moves_id` (`moves_id`),
            KEY `items_id` (`items_id`),
            KEY `status` (`status`)";
    $remote['admins'] = "
            `users_id`   INT {$sign}  NOT NULL DEFAULT '0',
            `login`      VARCHAR(255) NOT NULL DEFAULT '',
            `name`       VARCHAR(255) NOT NULL DEFAULT '',
            `salt`       VARCHAR(64)  NOT NULL DEFAULT '',
            `hash`       VARCHAR(128) NOT NULL DEFAULT '',
            `version`    VARCHAR(16)  NOT NULL DEFAULT '',
            `date_mod`   TIMESTAMP NULL DEFAULT NULL,
            PRIMARY KEY (`id`),
            UNIQUE KEY `users_id` (`users_id`)";
    foreach ($remote as $name => $columns) {
        $table = 'glpi_plugin_assetmgrstatus_remote_' . $name;
        if (!$DB->tableExists($table)) {
            $DB->doQuery("CREATE TABLE `{$table}` (`id` INT {$sign} NOT NULL AUTO_INCREMENT, {$columns})
                ENGINE=InnoDB DEFAULT CHARSET={$charset} COLLATE={$collation}");
        }
    }
    // Para o Desfazer: estado do GLPI antes da mudança e, no retorno da assistência, de qual item ele veio
    plugin_assetmgrstatus_add_columns('glpi_plugin_assetmgrstatus_remote_requests', [
        'states_id_before' => "ALTER TABLE `glpi_plugin_assetmgrstatus_remote_requests` ADD COLUMN `states_id_before` INT {$sign} NOT NULL DEFAULT '0'",
        'move_items_id'    => "ALTER TABLE `glpi_plugin_assetmgrstatus_remote_requests` ADD COLUMN `move_items_id` INT {$sign} NOT NULL DEFAULT '0'",
    ]);
    plugin_assetmgrstatus_add_columns('glpi_plugin_assetmgrstatus_remote_move_items', [
        'ready_at'         => "ALTER TABLE `glpi_plugin_assetmgrstatus_remote_move_items` ADD COLUMN `ready_at` TIMESTAMP NULL DEFAULT NULL",
        'ready_tried_at'   => "ALTER TABLE `glpi_plugin_assetmgrstatus_remote_move_items` ADD COLUMN `ready_tried_at` TIMESTAMP NULL DEFAULT NULL",
        'states_id_before' => "ALTER TABLE `glpi_plugin_assetmgrstatus_remote_move_items` ADD COLUMN `states_id_before` INT {$sign} NOT NULL DEFAULT '0'",
    ]);
    plugin_assetmgrstatus_add_columns('glpi_plugin_assetmgrstatus_remote_moves', [
        'signed_at'          => "ALTER TABLE `glpi_plugin_assetmgrstatus_remote_moves` ADD COLUMN `signed_at` TIMESTAMP NULL DEFAULT NULL",
        'signer_name'        => "ALTER TABLE `glpi_plugin_assetmgrstatus_remote_moves` ADD COLUMN `signer_name` VARCHAR(255) NOT NULL DEFAULT ''",
        'signature_sha256'   => "ALTER TABLE `glpi_plugin_assetmgrstatus_remote_moves` ADD COLUMN `signature_sha256` VARCHAR(64) NOT NULL DEFAULT ''",
        'person'             => "ALTER TABLE `glpi_plugin_assetmgrstatus_remote_moves` ADD COLUMN `person` VARCHAR(255) NOT NULL DEFAULT ''",
        'document_type'      => "ALTER TABLE `glpi_plugin_assetmgrstatus_remote_moves` ADD COLUMN `document_type` VARCHAR(3) NOT NULL DEFAULT ''",
        'document_encrypted' => "ALTER TABLE `glpi_plugin_assetmgrstatus_remote_moves` ADD COLUMN `document_encrypted` TEXT DEFAULT NULL",
    ]);
    plugin_assetmgrstatus_add_columns('glpi_plugin_assetmgrstatus_remote_settings', [
        'assignature_token' => "ALTER TABLE `glpi_plugin_assetmgrstatus_remote_settings` ADD COLUMN `assignature_token` TEXT DEFAULT NULL",
        'report_emails' => "ALTER TABLE `glpi_plugin_assetmgrstatus_remote_settings` ADD COLUMN `report_emails` TEXT DEFAULT NULL",
        'tralla_board' => "ALTER TABLE `glpi_plugin_assetmgrstatus_remote_settings` ADD COLUMN `tralla_board` INT {$sign} NOT NULL DEFAULT '1'",
        'admin_sha' => "ALTER TABLE `glpi_plugin_assetmgrstatus_remote_settings` ADD COLUMN `admin_sha` VARCHAR(64) NOT NULL DEFAULT ''",
    ]);

    return true;
}

function plugin_assetmgrstatus_add_columns(string $table, array $columns): void
{
    global $DB;

    foreach ($columns as $col => $sql) {
        $exists = $DB->request([
            'SELECT' => ['COLUMN_NAME'],
            'FROM'   => 'information_schema.COLUMNS',
            'WHERE'  => [
                'TABLE_SCHEMA' => $DB->dbdefault,
                'TABLE_NAME'   => $table,
                'COLUMN_NAME'  => $col,
            ],
            'LIMIT' => 1,
        ])->count() > 0;

        if (!$exists) {
            $DB->doQuery($sql) or die($DB->error());
        }
    }
}

function plugin_assetmgrstatus_install(): bool
{
    plugin_assetmgrstatus_schema();

    // Cria direitos nos perfis existentes
    PluginAssetmgrstatusProfile::install();

    // Cron diário: limpa PDFs de transferência após 7 dias (mantém dados para regenerar)
    try {
        if (class_exists('CronTask')) {
            $cron = new CronTask();
            if (!$cron->getFromDBByCrit(['itemtype' => 'GlpiPlugin\Assetmgrstatus\Transfer', 'name' => 'cleanupPdfs'])) {
                $cron->add([
                    'itemtype'      => 'GlpiPlugin\Assetmgrstatus\Transfer',
                    'name'          => 'cleanupPdfs',
                    'frequency'     => 86400,
                    'param'         => 0,
                    'state'         => 1,
                    'mode'          => 2,
                    'allowmode'     => 3,
                    'logs_lifetime' => 30,
                    'hourmin'       => 0,
                    'comment'       => 'AssetMgrStatus: remove PDFs de transferência após 7 dias, mantendo dados para regeneração',
                ]);
            }
        }
    } catch (\Throwable $e) {
        error_log('[assetmgrstatus] cron install: ' . $e->getMessage());
    }

    // Campo personalizado "Identificação" nos ativos
    \GlpiPlugin\Assetmgrstatus\RemoteIdent::installField();

    // Página das escolas: conversa com o Apps Script a cada minuto
    CronTask::register('GlpiPlugin\Assetmgrstatus\RemoteStatus', 'syncRemote', MINUTE_TIMESTAMP, [
        'state'   => CronTask::STATE_WAITING,
        'mode'    => CronTask::MODE_EXTERNAL,
        'comment' => 'AssetMgrStatus: página das escolas (Apps Script)',
    ]);

    return true;
}

function plugin_assetmgrstatus_update(string $old_version): bool
{
    plugin_assetmgrstatus_schema();
    return true;
}

function plugin_assetmgrstatus_uninstall(): bool
{
    global $DB;

    foreach ([
        'glpi_plugin_assetmgrstatus_records',
        'glpi_plugin_assetmgrstatus_histories',
        'glpi_plugin_assetmgrstatus_transfers',
        'glpi_plugin_assetmgrstatus_transfer_items',
        'glpi_plugin_assetmgrstatus_views',
        'glpi_plugin_assetmgrstatus_transfer_history',
        'glpi_plugin_assetmgrstatus_tecnicos',
        'glpi_plugin_assetmgrstatus_assinatura_history',
        'glpi_plugin_assetmgrstatus_user_filters',
        'glpi_plugin_assetmgrstatus_remote_settings',
        'glpi_plugin_assetmgrstatus_remote_logins',
        'glpi_plugin_assetmgrstatus_remote_requests',
        'glpi_plugin_assetmgrstatus_remote_logs',
        'glpi_plugin_assetmgrstatus_remote_admins',
        'glpi_plugin_assetmgrstatus_remote_moves',
        'glpi_plugin_assetmgrstatus_remote_idents',
        'glpi_plugin_assetmgrstatus_remote_checks',
        'glpi_plugin_assetmgrstatus_remote_move_items',
    ] as $table) {
        if ($DB->tableExists($table)) {
            $DB->doQuery("DROP TABLE `{$table}`");
        }
    }

    try {
        if (class_exists('CronTask')) {
            $cron = new CronTask();
            $cron->deleteByCriteria(['itemtype' => 'GlpiPlugin\Assetmgrstatus\Transfer', 'name' => 'cleanupPdfs']);
            $cron->deleteByCriteria(['itemtype' => 'GlpiPlugin\Assetmgrstatus\RemoteStatus', 'name' => 'syncRemote']);
        }
    } catch (\Throwable $e) {
        error_log('[assetmgrstatus] cron uninstall: ' . $e->getMessage());
    }

    PluginAssetmgrstatusProfile::uninstall();
    return true;
}

// Bloqueia edição de ativos que estão em transferência (descrição, etc)
function plugin_assetmgrstatus_pre_item_update(\CommonDBTM $item): bool
{
    global $PLUGIN_ASSETMGRSTATUS_BYPASS_LOCK, $DB;

    if (!empty($PLUGIN_ASSETMGRSTATUS_BYPASS_LOCK)) {
        return true;
    }

    $itemtype = $item->getType();
    $items_id = (int)($item->getID() ?: ($item->fields['id'] ?? 0));
    if (!$items_id) {
        // Tentativa de criação, não bloqueia
        return true;
    }

    // Verifica se é um dos tipos gerenciados pelo plugin
    $valid = [];
    foreach (['Desktop','Notebook','Celular','Tablet','Switch','Televisao','Firewall','RackdeRede','PlataformadeRecarga','AccessPoint'] as $t) {
        $valid[] = 'Glpi\\CustomAsset\\' . $t;
        $valid[] = 'Glpi\\CustomAsset\\' . $t . 'Asset';
    }
    if (!in_array($itemtype, $valid, true)) {
        return true;
    }
    try {
        \GlpiPlugin\Assetmgrstatus\RemoteIdent::preUpdate($item, $itemtype, $items_id);
    } catch (\Throwable $e) {
        error_log('[assetmgrstatus] identificação: ' . $e->getMessage());
    }

    try {
        $iter = $DB->request([
            'SELECT' => ['transfer_status', 'transfers_id'],
            'FROM'   => 'glpi_plugin_assetmgrstatus_records',
            'WHERE'  => ['itemtype' => $itemtype, 'items_id' => $items_id],
            'LIMIT'  => 1,
        ]);
        // Fallback: busca por items_id apenas (caso itemtype divergente)
        if ($iter->count() === 0) {
            $iter = $DB->request([
                'SELECT' => ['transfer_status', 'transfers_id'],
                'FROM'   => 'glpi_plugin_assetmgrstatus_records',
                'WHERE'  => ['items_id' => $items_id, 'transfer_status' => 'transferido'],
                'LIMIT'  => 1,
            ]);
        }
        if ($iter->count() === 0) {
            return true;
        }
        $row = $iter->current();
        if (($row['transfer_status'] ?? '') !== 'transferido') {
            return true;
        }

        // Bloqueia qualquer alteração direta no GLPI enquanto transferido
        // Permite apenas desbloqueio via Transfer::unlockAsset (que usa bypass flag)
        \Session::addMessageAfterRedirect(
            'Edição bloqueada: este ativo está em transferência (Transferência #' . str_pad((int)($row['transfers_id'] ?? 0), 4, '0', STR_PAD_LEFT) . ') e aguardando retorno do técnico. Nenhuma alteração na descrição pode ser feita até a devolução.',
            false,
            ERROR
        );
        return false;
    } catch (\Throwable $e) {
        // Em caso de erro, não bloqueia para não impedir uso
        return true;
    }
}