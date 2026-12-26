<?php

use Contao\CoreBundle\DataContainer\PaletteManipulator;

$GLOBALS['TL_DCA']['tl_user']['fields']['claudemcp'] = [
    'label' => &$GLOBALS['TL_LANG']['tl_user']['claudemcp'],
    'inputType' => 'checkbox',
    'options' => ['connect', 'write', 'publish', 'delete'],
    'reference' => &$GLOBALS['TL_LANG']['tl_user']['claudemcp_options'],
    'eval' => ['multiple' => true],
    'sql' => 'blob NULL',
];

PaletteManipulator::create()
    ->addLegend('claudemcp_legend', 'amg_legend', PaletteManipulator::POSITION_BEFORE)
    ->addField('claudemcp', 'claudemcp_legend', PaletteManipulator::POSITION_APPEND)
    ->applyToPalette('extend', 'tl_user')
    ->applyToPalette('custom', 'tl_user')
;
