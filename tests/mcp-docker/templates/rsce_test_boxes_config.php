<?php

// Testelement mit den Feldarten, die Themes üblicherweise verwenden.
return [
    'label' => ['Testboxen', 'Boxen mit Bild und Text'],
    'types' => ['content', 'module'],
    'standardFields' => ['cssID', 'headline'],
    'fields' => [
        'group' => ['label' => ['Allgemein', ''], 'inputType' => 'group'],
        'intro' => ['label' => ['Einleitung', 'Steht über den Boxen'], 'inputType' => 'text', 'eval' => ['maxlength' => 40]],
        'color' => ['label' => ['Farbe', ''], 'inputType' => 'select', 'options' => ['red' => 'Rot', 'blue' => 'Blau'], 'eval' => ['includeBlankOption' => true]],
        'day' => ['label' => ['Tag', ''], 'inputType' => 'text', 'eval' => ['rgxp' => 'date']],
        'size' => ['label' => ['Bildgröße', ''], 'inputType' => 'imageSize', 'options' => Contao\System::getContainer()->get('contao.image.sizes')->getAllOptions(), 'eval' => ['rgxp' => 'digit', 'includeBlankOption' => true]],
        'page' => ['label' => ['Seite', ''], 'inputType' => 'pageTree'],
        'images' => ['label' => ['Bilder', ''], 'inputType' => 'fileTree', 'eval' => ['fieldType' => 'checkbox', 'multiple' => true, 'filesOnly' => true]],
        'boxes' => [
            'label' => ['Boxen', ''],
            'elementLabel' => 'Box %s',
            'inputType' => 'list',
            'maxItems' => 4,
            'fields' => [
                'image' => ['label' => ['Bild', ''], 'inputType' => 'fileTree', 'eval' => ['fieldType' => 'radio', 'filesOnly' => true]],
                'headline' => ['label' => ['Überschrift', ''], 'inputType' => 'text'],
                'text' => ['label' => ['Text', ''], 'inputType' => 'textarea', 'eval' => ['rte' => 'tinyMCE']],
                'url' => ['label' => ['Link', ''], 'inputType' => 'url'],
                'newWindow' => ['label' => ['Neues Fenster', ''], 'inputType' => 'checkbox'],
                'icon' => ['label' => ['Icon', ''], 'inputType' => 'rocksolid_icon_picker', 'eval' => ['iconFont' => 'files/theme/icons.svg']],
                'points' => ['label' => ['Punkte', ''], 'inputType' => 'list', 'fields' => ['label' => ['label' => ['Punkt', ''], 'inputType' => 'text']]],
            ],
        ],
    ],
];
