<?php

declare(strict_types=1);

namespace AndiMb\ContaoClaudeMcpBundle\Mcp;

use Contao\CoreBundle\Security\ContaoCorePermissions;
use Contao\DC_Table;
use Contao\Input;
use Contao\System;

/**
 * Contaos eigener Datensatz-Editor ohne Oberfläche. Speichern, Prüfen, HTML-Filter, Alias,
 * Callbacks, Versionen, Papierkorb und Cache laufen damit exakt wie im Backend.
 */
final class McpTable extends DC_Table
{
    /** @var array<string, string> Feld => Fehlermeldung */
    public array $fieldErrors = [];

    /** @var list<string> */
    public array $handled = [];

    protected function row()
    {
        if (null === Input::post($this->strInputName)) {
            return '';
        }

        $this->handled[] = $this->strField;
        $html = (string) parent::row();

        if (preg_match_all('~<p class="tl_error[^"]*">(.*?)</p>~s', $html, $m)) {
            $this->fieldErrors[$this->strField] = html_entity_decode(strip_tags(implode(' ', $m[1])));
        }

        return '';
    }

    protected function render(string $component, array $parameters): string
    {
        return '';
    }

    /** Manche Auswahllisten (z. B. Vorlagen) lesen den Datensatz hier statt über getCurrentRecord(). */
    public function withActiveRecord(): static
    {
        $this->objActiveRecord = (object) $this->getCurrentRecord();

        return $this;
    }

    /** Felder, die im Backend für diesen Datensatz gerade sichtbar wären. */
    public function visibleFields(): array
    {
        $fields = [];

        // Contao 5.3 hat dafür noch keinen eigenen Dienst
        if (!System::getContainer()->has('contao.data_container.palette_builder')) {
            $security = System::getContainer()->get('security.helper');

            foreach (preg_split('/[;,]/', (string) $this->getPalette()) as $field) {
                $field = trim($field);

                if (\is_array($GLOBALS['TL_DCA'][$this->strTable]['fields'][$field] ?? null) && (!self::isFieldExcluded($this->strTable, $field) || $security->isGranted(ContaoCorePermissions::USER_CAN_EDIT_FIELD_OF_TABLE, $this->strTable.'::'.$field))) {
                    $fields[] = $field;
                }
            }

            return array_values(array_unique($fields));
        }

        foreach (System::getContainer()->get('contao.data_container.palette_builder')->getBoxes($this->getPalette(), $this->strTable) as $box) {
            foreach ($box['fields'] as $field) {
                if (!str_starts_with($field, '[')) {
                    $fields[] = $field;
                }
            }
        }

        return array_values(array_unique($fields));
    }

    /** Wie visibleFields(), aber als hätte der Datensatz diese Werte. Gespeichert wird nichts. */
    public function visibleFieldsFor(array $record): array
    {
        $current = $this->getCurrentRecord();

        try {
            self::setCurrentRecordCache($this->intId, $this->strTable, $record);

            return $this->visibleFields();
        } finally {
            self::setCurrentRecordCache($this->intId, $this->strTable, $current);
        }
    }
}
