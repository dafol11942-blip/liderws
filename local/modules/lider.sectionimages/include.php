<?php

use Bitrix\Main\Loader;

Loader::registerAutoLoadClasses('lider.sectionimages', [
    'Lider\\SectionImages\\AiProductCategoryClassifier' => 'lib/AiProductCategoryClassifier.php',
    'Lider\\SectionImages\\BraveImageClient' => 'lib/BraveImageClient.php',
    'Lider\\SectionImages\\BraveWebClient' => 'lib/BraveWebClient.php',
    'Lider\\SectionImages\\CandidateSelector' => 'lib/CandidateSelector.php',
    'Lider\\SectionImages\\CandidateStore' => 'lib/CandidateStore.php',
    'Lider\\SectionImages\\ImageDownloader' => 'lib/ImageDownloader.php',
    'Lider\\SectionImages\\OpenAiCompatibleClient' => 'lib/OpenAiCompatibleClient.php',
    'Lider\\SectionImages\\PreviewStore' => 'lib/PreviewStore.php',
    'Lider\\SectionImages\\ProductCandidateSelector' => 'lib/ProductCandidateSelector.php',
    'Lider\\SectionImages\\ProductCategoryClassifier' => 'lib/ProductCategoryClassifier.php',
    'Lider\\SectionImages\\ProductImageService' => 'lib/ProductImageService.php',
    'Lider\\SectionImages\\ProductRepository' => 'lib/ProductRepository.php',
    'Lider\\SectionImages\\ProductValueApplier' => 'lib/ProductValueApplier.php',
    'Lider\\SectionImages\\ProductValueGenerator' => 'lib/ProductValueGenerator.php',
    'Lider\\SectionImages\\PropertyRepository' => 'lib/PropertyRepository.php',
    'Lider\\SectionImages\\PropertySchemaApplier' => 'lib/PropertySchemaApplier.php',
    'Lider\\SectionImages\\PropertySchemaGenerator' => 'lib/PropertySchemaGenerator.php',
    'Lider\\SectionImages\\SectionRepository' => 'lib/SectionRepository.php',
    'Lider\\SectionImages\\SectionImageService' => 'lib/SectionImageService.php',
    'Lider\\SectionImages\\WebPageDownloader' => 'lib/WebPageDownloader.php',
]);
