<?php

require_once __DIR__ . '/src/compat.php';
require_once __DIR__ . '/src/notificagl.php';

define('PLUGIN_ASSETMGRSTATUS_VERSION', '2.9.0');
define('PLUGIN_ASSETMGRSTATUS_MIN_GLPI', '10.0.0');
define('PLUGIN_ASSETMGRSTATUS_MAX_GLPI', '12.0.99');

function plugin_version_assetmgrstatus(): array
{
    return [
        'name'         => '[URE] Inventário de Ativos',
        'version'      => PLUGIN_ASSETMGRSTATUS_VERSION,
        'author'       => 'Leonardo Poiatti Fação',
        'license'      => 'GPL v2+',
        'homepage'     => 'https://github.com/poiattileo/assetmgrstatus',
        'requirements' => ['glpi' => ['min' => PLUGIN_ASSETMGRSTATUS_MIN_GLPI, 'max' => PLUGIN_ASSETMGRSTATUS_MAX_GLPI]],
    ];
}

function plugin_assetmgrstatus_check_prerequisites(): bool
{
    if (version_compare(GLPI_VERSION, PLUGIN_ASSETMGRSTATUS_MIN_GLPI, 'lt')) {
        echo 'Este plugin requer GLPI ' . PLUGIN_ASSETMGRSTATUS_MIN_GLPI . ' ou superior.';
        return false;
    }
    return true;
}

function plugin_assetmgrstatus_check_config(bool $verbose = false): bool { return true; }

function plugin_init_assetmgrstatus(): void
{
    global $PLUGIN_HOOKS;

    // Avisos que aparecem na Central de Avisos (plugin notificagl), se ela estiver instalada.
    $PLUGIN_HOOKS['notificagl_avisos']['assetmgrstatus'] = 'assetmgrstatus_notificagl_avisos';
    $PLUGIN_HOOKS['notificagl_fila']['assetmgrstatus'] = 'assetmgrstatus_notificagl_fila';
    $PLUGIN_HOOKS['notificagl_enviar_agora']['assetmgrstatus'] = 'assetmgrstatus_notificagl_enviar_agora';

    // Endpoint do Assignat-ure: autenticado só pelo token, sem sessão.
    if (class_exists(\Glpi\Http\Firewall::class)) {
        \Glpi\Http\Firewall::addPluginStrategyForLegacyScripts('assetmgrstatus', '#^/front/assignature\.php$#', \Glpi\Http\Firewall::STRATEGY_NO_CHECK);
    }

    // CSRF compliance - no GLPI 12 o hook foi removido (CheckCsrfListener cuida);
    // mantém true apenas no GLPI <12 para proteger POST (mesmo esquema do kanpro/protocolo).
    if (!ams_is_glpi12_plus()) {
        $PLUGIN_HOOKS['csrf_compliant']['assetmgrstatus'] = true;
    }
    $PLUGIN_HOOKS['change_profile']['assetmgrstatus'] = ['PluginAssetmgrstatusProfile', 'changeProfile'];
    $PLUGIN_HOOKS['cron']['assetmgrstatus'] = ['GlpiPlugin\Assetmgrstatus\Transfer', 'cronCleanupPdfs'];

    $PLUGIN_HOOKS['secured_fields']['assetmgrstatus'] = [
        'glpi_plugin_assetmgrstatus_remote_settings.secret_encrypted',
        'glpi_plugin_assetmgrstatus_remote_moves.document_encrypted',
        'glpi_plugin_assetmgrstatus_remote_settings.assignature_token',
    ];
    Plugin::registerClass(\GlpiPlugin\Assetmgrstatus\RemoteStatus::class);

    Plugin::registerClass(\GlpiPlugin\Assetmgrstatus\MaintenanceRecord::class, [
        'addtabon' => [
            'Glpi\\CustomAsset\\DesktopAsset',
            'Glpi\\CustomAsset\\NotebookAsset',
            'Glpi\\CustomAsset\\CelularAsset',
            'Glpi\\CustomAsset\\TabletAsset',
        ]
    ]);

    Plugin::registerClass(\GlpiPlugin\Assetmgrstatus\Stats::class);

    Plugin::registerClass('PluginAssetmgrstatusProfile', ['addtabon' => 'Profile']);

    if (Session::getLoginUserID()) {
        $css_version = @filemtime(__DIR__ . '/public/css/assetmgrstatus.css') ?: time();
        $js_version  = @filemtime(__DIR__ . '/public/js/assetmgrstatus.js') ?: time();

        $PLUGIN_HOOKS['add_css']['assetmgrstatus']        = ['public/css/assetmgrstatus.css?v=' . $css_version];
        $PLUGIN_HOOKS['add_javascript']['assetmgrstatus'] = ['public/js/assetmgrstatus.js?v=' . $js_version];

        // Bloqueia edição de ativos em transferência (descrição, etc) — hook pre_item_update
        $asset_types = ['Desktop','Notebook','Celular','Tablet','Switch','Televisao','Firewall','RackdeRede','PlataformadeRecarga','AccessPoint'];
        $pre_update = [];
        foreach ($asset_types as $t) {
            $pre_update['Glpi\\CustomAsset\\' . $t] = 'plugin_assetmgrstatus_pre_item_update';
            $pre_update['Glpi\\CustomAsset\\' . $t . 'Asset'] = 'plugin_assetmgrstatus_pre_item_update';
        }
        $PLUGIN_HOOKS['pre_item_update']['assetmgrstatus'] = $pre_update;

        if (Session::haveRight('plugin_assetmgrstatus', READ)) {
            $PLUGIN_HOOKS['menu_toadd']['assetmgrstatus'] = [
                'tools' => 'PluginAssetmgrstatusMenu',
            ];
        }
    }
}

/** O Assignat-ure chama com token, sem sessão do GLPI. */
function plugin_assetmgrstatus_boot(): void
{
    if (class_exists(\Glpi\Http\SessionManager::class)) {
        \Glpi\Http\SessionManager::registerPluginStatelessPath('assetmgrstatus', '#^/front/assignature\.php$#');
    }
}
