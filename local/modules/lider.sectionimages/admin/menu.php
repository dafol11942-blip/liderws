<?php

use Bitrix\Main\Localization\Loc;

Loc::loadMessages(__FILE__);

return [
    'parent_menu' => 'global_menu_content',
    'section' => 'lider_sectionimages',
    'sort' => 900,
    'text' => Loc::getMessage('LIDER_SECTIONIMAGES_MENU_TEXT'),
    'title' => Loc::getMessage('LIDER_SECTIONIMAGES_MENU_TITLE'),
    'icon' => 'iblock_menu_icon',
    'page_icon' => 'iblock_page_icon',
    'items_id' => 'menu_lider_sectionimages',
    'items' => [
        [
            'text' => Loc::getMessage('LIDER_SECTIONIMAGES_MENU_ITEM'),
            'title' => Loc::getMessage('LIDER_SECTIONIMAGES_MENU_TITLE'),
            'url' => 'lider_sectionimages.php?lang=' . LANGUAGE_ID,
            'more_url' => ['lider_sectionimages.php'],
        ],
        [
            'text' => Loc::getMessage('LIDER_SECTIONIMAGES_MENU_PRODUCTS'),
            'title' => Loc::getMessage('LIDER_SECTIONIMAGES_MENU_PRODUCTS'),
            'url' => 'lider_sectionimages.php?entity=products&lang=' . LANGUAGE_ID,
            'more_url' => ['lider_sectionimages.php', 'lider_productimages.php'],
        ],
        [
            'text' => Loc::getMessage('LIDER_SECTIONIMAGES_MENU_PROPERTIES'),
            'title' => Loc::getMessage('LIDER_SECTIONIMAGES_MENU_PROPERTIES'),
            'url' => 'lider_sectionimages.php?entity=properties&lang=' . LANGUAGE_ID,
            'more_url' => ['lider_sectionimages.php'],
        ],
    ],
];
