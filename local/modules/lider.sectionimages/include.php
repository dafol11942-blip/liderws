<?php

use Bitrix\Main\Loader;

Loader::registerAutoLoadClasses('lider.sectionimages', [
    'Lider\\SectionImages\\BraveImageClient' => 'lib/BraveImageClient.php',
    'Lider\\SectionImages\\CandidateSelector' => 'lib/CandidateSelector.php',
    'Lider\\SectionImages\\ImageDownloader' => 'lib/ImageDownloader.php',
    'Lider\\SectionImages\\PreviewStore' => 'lib/PreviewStore.php',
    'Lider\\SectionImages\\SectionRepository' => 'lib/SectionRepository.php',
    'Lider\\SectionImages\\SectionImageService' => 'lib/SectionImageService.php',
]);
