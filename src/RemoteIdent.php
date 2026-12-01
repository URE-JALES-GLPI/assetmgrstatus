<?php

namespace GlpiPlugin\Assetmgrstatus;

use Throwable;

if (!defined('GLPI_ROOT')) {
    die("Sorry. You can't access directly to this file");
}

/**
 * Identificação: número que a escola dá a cada máquina, sem repetir dentro da escola.
 * Fica na tabela do plugin (que garante o número único) e no campo personalizado "Identificação" do
 * ativo. Quem editar o campo no GLPI muda também aqui, desde que o número esteja livre.
 */
class RemoteIdent
{
    public const TABLE = 'glpi_plugin_assetmgrstatus_remote_idents';
    public const FIELD = 'identificacao';
    public const MAX   = 999999;

    /** Número válido, 0 para vazio ou null quando não dá para usar. */
    public static function parse($value): ?int
    {
        $text = is_scalar($value) ? trim((string) $value) : '';
        if ($text === '' && ($value === null || is_scalar($value))) {
            return 0;
        }
        if (!preg_match('/^[0-9]{1,6}$/D', $text)) {
            return null;
        }
        return (int) $text > 0 ? (int) $text : null;
    }

    /** Como o número aparece: de 1 a 9 com zero na frente (01, 02...). Vazio quando não há. */
    public static function format(int $number): string
    {
        return $number > 0 ? sprintf('%02d', $number) : '';
    }

    /** @return array<string, array<string, mixed>> */
    private static function rows(): array
    {
        global $DB;
        $rows = [];
        foreach ($DB->request(['FROM' => self::TABLE]) as $row) {
            $rows[$row['itemtype'] . '#' . $row['items_id']] = $row;
        }
        return $rows;
    }

    /** @return array<string, int> "itemtype#id" => número. */
    public static function numbers(): array
    {
        return array_map(static fn (array $row): int => (int) $row['number'], self::rows());
    }

    /** Para as telas do Inventário: sem a tabela (antes do Atualizar), segue sem números. @return array<string, int> */
    public static function numbersSafe(): array
    {
        try {
            return self::numbers();
        } catch (Throwable $e) {
            return [];
        }
    }

    /** Ids do tipo com este número, para a busca do Inventário ([0] quando não há). @return int[] */
    public static function idsFor(int $number, string $itemtype): array
    {
        global $DB;
        $ids = [];
        try {
            foreach ($DB->request(['FROM' => self::TABLE, 'WHERE' => ['itemtype' => $itemtype, 'number' => $number]]) as $row) {
                $ids[] = (int) $row['items_id'];
            }
        } catch (Throwable $e) {
            $ids = [];
        }
        return $ids ?: [0];
    }

    public static function number(string $itemtype, int $itemsId): int
    {
        global $DB;
        try {
            $row = $DB->request(['FROM' => self::TABLE, 'WHERE' => ['itemtype' => $itemtype, 'items_id' => $itemsId], 'LIMIT' => 1])->current();
        } catch (Throwable $e) {
            return 0;
        }
        return is_array($row) ? (int) $row['number'] : 0;
    }

    /** Outra máquina da mesma escola já usa este número? */
    public static function taken(int $entityId, int $number, string $itemtype, int $itemsId): bool
    {
        global $DB;
        $row = $DB->request(['FROM' => self::TABLE, 'WHERE' => ['entities_id' => $entityId, 'number' => $number], 'LIMIT' => 1])->current();
        return is_array($row) && ((string) $row['itemtype'] !== $itemtype || (int) $row['items_id'] !== $itemsId);
    }

    private static function set(string $itemtype, int $itemsId, int $entityId, int $number): void
    {
        global $DB;
        $DB->delete(self::TABLE, ['itemtype' => $itemtype, 'items_id' => $itemsId]);
        if ($number > 0) {
            $DB->insert(self::TABLE, ['itemtype' => $itemtype, 'items_id' => $itemsId, 'entities_id' => $entityId, 'number' => $number, 'date_mod' => date('Y-m-d H:i:s')]);
        }
    }

    /** @return array<int, int> Tipo de ativo (definição) => id do campo personalizado. */
    private static function fields(): array
    {
        global $DB;
        $fields = [];
        if ($DB->tableExists('glpi_assets_customfielddefinitions')) {
            foreach ($DB->request(['SELECT' => ['id', 'assets_assetdefinitions_id'], 'FROM' => 'glpi_assets_customfielddefinitions',
                'WHERE' => ['system_name' => self::FIELD]]) as $row) {
                $fields[(int) $row['assets_assetdefinitions_id']] = (int) $row['id'];
            }
        }
        return $fields;
    }

    /** Grava só esta chave no campo personalizado, com registro no Histórico do ativo. */
    private static function writeField(string $itemtype, int $itemsId, int $number, string $who, array $fields): void
    {
        global $DB;
        $row = $DB->request(['SELECT' => ['id', 'assets_assetdefinitions_id', 'custom_fields'], 'FROM' => 'glpi_assets_assets', 'WHERE' => ['id' => $itemsId], 'LIMIT' => 1])->current();
        $fieldId = is_array($row) ? ($fields[(int) $row['assets_assetdefinitions_id']] ?? 0) : 0;
        if ($fieldId <= 0) {
            return;
        }
        $custom = json_decode((string) ($row['custom_fields'] ?? ''), true);
        $custom = is_array($custom) ? $custom : [];
        $value  = self::format($number);
        $before = is_scalar($custom[$fieldId] ?? '') ? (string) ($custom[$fieldId] ?? '') : '';
        $custom[$fieldId] = $value;
        $DB->update('glpi_assets_assets', ['custom_fields' => json_encode($custom)], ['id' => $itemsId]);
        if ($before !== $value && class_exists('\Log')) {
            \Log::history($itemsId, $itemtype, [0, '', 'Identificação: ' . ($before !== '' ? $before : 'vazia') . ' → ' . ($value !== '' ? $value : 'vazia') . ($who !== '' ? ' (' . $who . ')' : '')],
                '', \Log::HISTORY_LOG_SIMPLE_MESSAGE);
        }
    }

    /** Identificações enviadas pela escola: valem todas ou nenhuma. */
    public static function ingest(array $batch): bool
    {
        global $DB;
        $uuid = is_string($batch['uuid'] ?? null) ? $batch['uuid'] : '';
        if (!preg_match('/^[a-f0-9]{32}$/D', $uuid) || RemoteStatus::exists(RemoteStatus::LOGS, $uuid)) {
            return false;
        }
        $entityId = (int) ($batch['entity'] ?? -1);
        $login    = $DB->request(['FROM' => RemoteStatus::LOGINS, 'WHERE' => ['entities_id' => $entityId], 'LIMIT' => 1])->current();
        $who      = RemoteStatus::text($batch['by'] ?? '', 120) . ' · ' . RemoteStatus::text($batch['via'] ?? '', 120);
        $school   = RemoteStatus::names('glpi_entities')[$entityId] ?? ('entidade ' . $entityId);
        $items    = array_slice((array) ($batch['items'] ?? []), 0, 50);
        $error    = !is_array($login) || (int) $login['is_active'] !== 1 ? 'o login desta escola está desativado' : ($items === [] ? 'nenhuma máquina' : '');
        if (isset($batch['user']) && !RemoteStatus::validAdmin($batch)) {
            $error = 'o acesso da URE não vale mais';
        }
        $changes  = [];
        foreach ($error === '' ? $items : [] as $item) {
            $id      = is_array($item) ? (int) ($item['id'] ?? 0) : 0;
            $number  = is_array($item) ? self::parse($item['number'] ?? null) : null;
            $machine = RemoteStatus::machine($id);
            if ($machine === null || $machine['entities_id'] !== $entityId) {
                $error = 'máquina de outra escola';
            } elseif ($number === null) {
                $error = 'número inválido em ' . $machine['name'];
            } else {
                $changes[$id] = [$machine, $number];
            }
        }
        if ($error === '') {
            // O que fica valendo na escola depois da troca: assim dá para inverter números entre duas máquinas.
            $used = [];
            foreach (self::rows() as $key => $row) {
                if ((int) $row['entities_id'] === $entityId) {
                    $used[$key] = (int) $row['number'];
                }
            }
            foreach ($changes as $id => [$machine, $number]) {
                $used[$machine['itemtype'] . '#' . $id] = $number;
            }
            $used = array_filter($used);
            if (count($used) !== count(array_unique($used))) {
                $error = 'número já usado em outra máquina da escola';
            }
        }
        $DB->beginTransaction();
        try {
            if ($error === '') {
                $fields = self::fields();
                // Primeiro libera, depois grava: o banco não aceita o mesmo número duas vezes.
                foreach ($changes as $id => [$machine]) {
                    $DB->delete(self::TABLE, ['itemtype' => $machine['itemtype'], 'items_id' => $id]);
                }
                $text = [];
                foreach ($changes as $id => [$machine, $number]) {
                    self::set((string) $machine['itemtype'], $id, $entityId, $number);
                    self::writeField((string) $machine['itemtype'], $id, $number, $who, $fields);
                    $text[] = $machine['name'] . ' = ' . (self::format($number) ?: 'vazia');
                }
                RemoteStatus::log('page', $school . ': identificação por ' . $who . ': ' . implode(', ', $text), $uuid);
            } else {
                RemoteStatus::log('page', $school . ': identificação não aceita, ' . $error . ' (' . $who . ')', $uuid);
            }
            $DB->commit();
        } catch (Throwable $e) {
            $DB->rollBack();
            if (RemoteStatus::exists(RemoteStatus::LOGS, $uuid)) {
                return false;
            }
            throw $e;
        }
        return $error === '';
    }

    /** Iguala o plugin e o campo do ativo depois de edição no GLPI, importação, troca de escola ou exclusão. */
    public static function reconcile(array $machines): void
    {
        global $DB;
        $rows = self::rows();
        $byKey = [];
        foreach ($machines as $m) {
            $byKey[$m['itemtype'] . '#' . $m['id']] = $m;
        }
        foreach ($rows as $key => $row) {
            if (!isset($byKey[$key]) || $byKey[$key]['entities_id'] !== (int) $row['entities_id']) {
                $DB->delete(self::TABLE, ['id' => (int) $row['id']]);
                unset($rows[$key]);
            }
        }
        $fields = self::fields();
        if ($fields === [] || $machines === []) {
            return;
        }
        foreach ($DB->request(['SELECT' => ['id', 'assets_assetdefinitions_id', 'custom_fields'], 'FROM' => 'glpi_assets_assets',
            'WHERE' => ['id' => array_map(static fn (array $m): int => $m['id'], array_values($machines))]]) as $asset) {
            $m = $machines[(int) $asset['id']] ?? null;
            $fieldId = $fields[(int) $asset['assets_assetdefinitions_id']] ?? 0;
            if ($m === null || $fieldId === 0) {
                continue;
            }
            $custom  = json_decode((string) ($asset['custom_fields'] ?? ''), true);
            $written = is_array($custom) && array_key_exists($fieldId, $custom) && $custom[$fieldId] !== null;
            $value   = $written ? self::parse($custom[$fieldId]) : 0;
            $number  = (int) ($rows[$m['itemtype'] . '#' . $m['id']]['number'] ?? 0);
            if ($value === $number) {
                // Mesmo número sem o zero da frente (1 → 01): só acerta o texto.
                if ($written && $number > 0 && (string) $custom[$fieldId] !== self::format($number)) {
                    self::writeField($m['itemtype'], $m['id'], $number, '', $fields);
                }
                continue;
            }
            $usable = $written && $value !== null && ($value === 0 || !self::taken($m['entities_id'], $value, $m['itemtype'], $m['id']));
            if ($usable) {
                self::set($m['itemtype'], $m['id'], $m['entities_id'], $value);
                if ($value > 0 && (string) $custom[$fieldId] !== self::format($value)) {
                    self::writeField($m['itemtype'], $m['id'], $value, '', $fields);
                }
                continue;
            }
            // Repetido ou inválido: volta o que estava valendo.
            self::writeField($m['itemtype'], $m['id'], $number, 'página das escolas', $fields);
            if ($written) {
                RemoteStatus::log('error', mb_substr($m['name'], 0, 120) . ': identificação "' . RemoteStatus::text($custom[$fieldId], 20) . '" repetida ou inválida foi desfeita');
            }
        }
    }

    /** Edição direta no ativo: avisa na hora e não deixa salvar número repetido. Os outros campos são salvos. */
    public static function preUpdate(\CommonDBTM $item, string $itemtype, int $itemsId): void
    {
        $key = 'custom_' . self::FIELD;
        if (!is_array($item->input) || !array_key_exists($key, $item->input)) {
            return;
        }
        $number = self::parse($item->input[$key]);
        $entity = (int) ($item->fields['entities_id'] ?? 0);
        if ($number === null) {
            $message = 'Identificação não salva: use só números, de 1 a ' . self::MAX . '.';
        } elseif ($number > 0 && self::taken($entity, $number, $itemtype, $itemsId)) {
            $message = 'Identificação não salva: o número ' . self::format($number) . ' já está em outra máquina desta escola.';
        } else {
            $item->input[$key] = self::format($number);
            return;
        }
        unset($item->input[$key]);
        \Session::addMessageAfterRedirect($message, false, ERROR);
    }

    /** Cria o campo "Identificação" nos tipos da página. Campo que já existe não é alterado. */
    public static function installField(): void
    {
        global $DB;
        $class = '\Glpi\Asset\CustomFieldDefinition';
        if (!class_exists($class) || !$DB->tableExists('glpi_assets_customfielddefinitions')) {
            return;
        }
        $existing = self::fields();
        foreach ($DB->request(['SELECT' => ['id', 'system_name', 'fields_display'], 'FROM' => 'glpi_assets_assetdefinitions',
            'WHERE' => ['system_name' => RemoteStatus::TYPES]]) as $definition) {
            $definitionId = (int) $definition['id'];
            if (isset($existing[$definitionId])) {
                continue;
            }
            try {
                $id = (int) (new $class())->add([
                    'assets_assetdefinitions_id' => $definitionId,
                    'system_name'                => self::FIELD,
                    'label'                      => 'Identificação',
                    'type'                       => 'Glpi\\Asset\\CustomFieldType\\StringType',
                    'field_options'              => [],
                ]);
                if ($id <= 0) {
                    error_log('[assetmgrstatus] não foi possível criar o campo Identificação em ' . $definition['system_name']);
                    continue;
                }
                // Se a ordem dos campos do formulário foi personalizada, o novo entra no fim.
                $display = json_decode((string) ($definition['fields_display'] ?? ''), true);
                if (is_array($display) && $display !== []) {
                    $display[] = ['key' => 'custom_' . self::FIELD, 'order' => max(array_map('intval', array_column($display, 'order')) ?: [0]) + 1, 'field_options' => []];
                    $DB->update('glpi_assets_assetdefinitions', ['fields_display' => json_encode($display)], ['id' => $definitionId]);
                }
            } catch (Throwable $e) {
                error_log('[assetmgrstatus] campo Identificação em ' . $definition['system_name'] . ': ' . $e->getMessage());
            }
        }
    }
}
