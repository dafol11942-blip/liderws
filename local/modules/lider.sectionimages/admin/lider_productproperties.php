<?php

use Bitrix\Main\Config\Option;
use Lider\SectionImages\AiProductCategoryClassifier;
use Lider\SectionImages\CandidateStore;
use Lider\SectionImages\OpenAiCompatibleClient;
use Lider\SectionImages\ProductCategoryClassifier;
use Lider\SectionImages\ProductRepository;
use Lider\SectionImages\ProductValueApplier;
use Lider\SectionImages\ProductValueGenerator;
use Lider\SectionImages\PropertyRepository;
use Lider\SectionImages\PropertySchemaApplier;
use Lider\SectionImages\PropertySchemaGenerator;

global $APPLICATION, $USER;

$imageMode = 'all';
$sessionKey = 'LIDER_PRODUCT_CLASSIFICATION';
$activeTab = (string)($_GET['tab'] ?? 'classification');
if (!in_array($activeTab, ['products', 'classification', 'schemas', 'values', 'publish', 'settings'], true)) {
    $activeTab = 'classification';
}
$criteria = [
    'search' => trim((string)($_GET['search'] ?? '')),
    'branch' => trim((string)($_GET['branch'] ?? '')),
    'image_mode' => $imageMode,
    'classification_mode' => (string)($_GET['classification_mode'] ?? 'pending'),
    'category_filter' => (string)($_GET['category_filter'] ?? 'pending'),
    'value_status' => (string)($_GET['value_status'] ?? 'pending'),
    'page' => max(1, (int)($_GET['page'] ?? 1)),
];
$actionUrl = $APPLICATION->GetCurPage() . '?' . http_build_query(array_merge(
    ['entity' => 'properties', 'lang' => LANGUAGE_ID, 'tab' => $activeTab],
    array_filter($criteria, static fn($value): bool => $value !== '')
));
$h = static fn($value): string => htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$errors = [];
$successes = [];
$productsRepository = new ProductRepository();
$classifier = new ProductCategoryClassifier();
$candidateStore = new CandidateStore((int)$USER->GetID(), 'product-categories');
$schemaStore = new CandidateStore((int)$USER->GetID(), 'property-schemas');
$valueStore = new CandidateStore((int)$USER->GetID(), 'property-values');
$propertyRepository = new PropertyRepository();
$schemaGenerator = new PropertySchemaGenerator(null, $propertyRepository);
$valueGenerator = new ProductValueGenerator(null, $propertyRepository);
$moduleId = 'lider.sectionimages';
$environmentKey = getenv('OPENAI_API_KEY');
$hasEnvironmentKey = is_string($environmentKey) && trim($environmentKey) !== '';
$aiApiKey = $hasEnvironmentKey
    ? trim($environmentKey)
    : trim((string)Option::get($moduleId, 'ai_api_key', ''));
$environmentEndpoint = getenv('OPENAI_CHAT_COMPLETIONS_URL');
$hasEnvironmentEndpoint = is_string($environmentEndpoint) && trim($environmentEndpoint) !== '';
$aiEndpoint = $hasEnvironmentEndpoint
    ? trim($environmentEndpoint)
    : trim((string)Option::get($moduleId, 'ai_endpoint', OpenAiCompatibleClient::DEFAULT_ENDPOINT));
$environmentModel = getenv('OPENAI_MODEL');
$hasEnvironmentModel = is_string($environmentModel) && trim($environmentModel) !== '';
$aiModel = $hasEnvironmentModel
    ? trim($environmentModel)
    : trim((string)Option::get($moduleId, 'ai_model', OpenAiCompatibleClient::DEFAULT_MODEL));
$aiRequestDelayMs = (int)Option::get($moduleId, 'ai_request_delay_ms', 1000);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = (string)($_POST['action'] ?? '');
    if (!check_bitrix_sessid()) {
        $errors[] = 'Сессия истекла. Обновите страницу и повторите действие.';
    } else {
        if ($action === 'save_categories') {
            $categoryNames = (array)($_POST['category_names'] ?? []);
            if (count($categoryNames) > 200) {
                $errors[] = 'За один запуск можно сохранить не более 200 категорий товаров.';
            } else {
                $saved = 0;
                foreach ($candidateStore->all() as $productId => $found) {
                    if (!array_key_exists($productId, $categoryNames)) {
                        continue;
                    }
                    $categoryName = $categoryNames[$productId];
                    if (!is_string($categoryName)) {
                        $errors[] = 'Товар #' . $productId . ': некорректное название категории.';
                        continue;
                    }
                    if (trim($categoryName) === (string)$found['classification']['category_name']) {
                        continue;
                    }
                    try {
                        $found['classification'] = $classifier->classifyManually($categoryName, (array)$found['product']);
                        $found['updated_at'] = date('c');
                        $candidateStore->put((int)$productId, $found);
                        $saved++;
                    } catch (Throwable $e) {
                        $errors[] = 'Товар «' . $found['product']['NAME'] . '»: ' . $e->getMessage();
                    }
                }
                $successes[] = $saved > 0
                    ? 'Исправлено категорий в черновике: ' . $saved . '. Товары и разделы не изменены.'
                    : 'Изменений нет: названия категорий не отличаются от уже сохранённых. Черновик сохранён для следующих этапов.';
            }
        } elseif ($action === 'bulk_delete_values') {
            $categoryId = (string)($_POST['category_id'] ?? '');
            $productIds = array_values(array_unique(array_filter(array_map('intval', (array)($_POST['apply_product_ids'] ?? [])))));
            if (!$productIds) {
                $errors[] = 'Выберите черновики товаров для удаления.';
            } elseif (count($productIds) > 50) {
                $errors[] = 'За один запуск можно удалить не более 50 черновиков.';
            } else {
                $removed = 0;
                foreach ($productIds as $productId) {
                    $draft = $valueStore->get($productId);
                    if ($draft && (string)($draft['category_id'] ?? '') === $categoryId) {
                        $valueStore->remove($productId);
                        $removed++;
                    }
                }
                $successes[] = 'Удалено черновиков для повторной обработки: ' . $removed . '. Карточки товаров не изменены.';
            }
        } elseif ($action === 'bulk_apply_values') {
            $categoryId = (string)($_POST['category_id'] ?? '');
            $productIds = array_values(array_unique(array_filter(array_map('intval', (array)($_POST['apply_product_ids'] ?? [])))));
            if (!$productIds) {
                $errors[] = 'Выберите черновики товаров для записи.';
            } elseif (count($productIds) > 50) {
                $errors[] = 'За один запуск можно записать не более 50 черновиков.';
            } else {
                @set_time_limit(300);
                $applier = new ProductValueApplier(new PropertyRepository());
                $totals = ['written' => 0, 'existing' => 0, 'errors' => 0, 'products' => 0];
                foreach ($productIds as $productId) {
                    $draft = $valueStore->get($productId);
                    if (!$draft || (string)($draft['category_id'] ?? '') !== $categoryId) {
                        $errors[] = 'Черновик товара #' . $productId . ' не найден в текущей категории.';
                        continue;
                    }
                    try {
                        $report = $applier->apply($draft, (int)$USER->GetID());
                        $draft['last_apply_report'] = $report;
                        $valueStore->put($productId, $draft);
                        $totals['written'] += count($report['written']);
                        $totals['existing'] += count($report['existing']);
                        $totals['errors'] += count($report['errors']);
                        $totals['products']++;
                        foreach ($report['errors'] as $error) {
                            $errors[] = 'Товар «' . $draft['product']['NAME'] . '»: ' . $error;
                        }
                    } catch (Throwable $e) {
                        $errors[] = 'Товар «' . $draft['product']['NAME'] . '»: ' . $e->getMessage();
                    }
                }
                $successes[] = 'Массовая запись завершена: товаров ' . $totals['products']
                    . ', записано значений ' . $totals['written'] . ', уже заполнено '
                    . $totals['existing'] . ', ошибок ' . $totals['errors'] . '.';
            }
        } elseif ($action === 'delete_values') {
            $productId = (int)($_POST['product_id'] ?? 0);
            $draft = $productId > 0 ? $valueStore->get($productId) : null;
            if ($draft) {
                $valueStore->remove($productId);
                $successes[] = 'Черновик значений товара «' . $draft['product']['NAME'] . '» удалён. Карточка товара не изменена.';
            }
        } elseif ($action === 'clear_values') {
            $categoryId = (string)($_POST['category_id'] ?? '');
            $removed = 0;
            foreach ($valueStore->all() as $productId => $draft) {
                if ((string)($draft['category_id'] ?? '') === $categoryId) {
                    $valueStore->remove((int)$productId);
                    $removed++;
                }
            }
            $successes[] = 'Удалено черновиков значений: ' . $removed . '. Карточки товаров не изменены.';
        } elseif ($action === 'save_values') {
            $productId = (int)($_POST['product_id'] ?? 0);
            $draft = $productId > 0 ? $valueStore->get($productId) : null;
            if (!$draft) {
                $errors[] = 'Черновик значений товара не найден.';
            } else {
                $submitted = (array)($_POST['values'] ?? []);
                try {
                    foreach ($draft['properties'] as $code => $property) {
                        if (!empty($property['existing_values']) || !isset($submitted[$code])) {
                            continue;
                        }
                        $input = (array)$submitted[$code];
                        if (empty($input['selected'])) {
                            $draft['properties'][$code]['selected'] = false;
                            continue;
                        }
                        $value = $valueGenerator->normalizeManualValue($input['value'] ?? '', $property);
                        $draft['properties'][$code]['value'] = $value;
                        $draft['properties'][$code]['selected'] = !empty($input['selected']) && $value !== null && $value !== [];
                        $draft['properties'][$code]['source'] = $value !== null && $value !== [] ? 'manual' : '';
                        $draft['properties'][$code]['confidence'] = $value !== null && $value !== [] ? 'high' : '';
                        $draft['properties'][$code]['evidence'] = $value !== null && $value !== [] ? 'Исправлено вручную' : '';
                        $draft['properties'][$code]['source_url'] = '';
                    }
                    $draft['updated_at'] = date('c');
                    $valueStore->put($productId, $draft);
                    $successes[] = 'Черновик значений товара «' . $draft['product']['NAME'] . '» сохранён.';
                } catch (Throwable $e) {
                    $errors[] = $e->getMessage();
                }
            }
        } elseif ($action === 'apply_values') {
            $productId = (int)($_POST['product_id'] ?? 0);
            $draft = $productId > 0 ? $valueStore->get($productId) : null;
            if (!$draft) {
                $errors[] = 'Черновик значений товара не найден.';
            } else {
                try {
                    $applier = new ProductValueApplier(new PropertyRepository());
                    $report = $applier->apply($draft, (int)$USER->GetID());
                    $draft['last_apply_report'] = $report;
                    $valueStore->put($productId, $draft);
                    $successes[] = 'Товар «' . $draft['product']['NAME'] . '»: записано '
                        . count($report['written']) . ', уже заполнено ' . count($report['existing'])
                        . ', ошибок ' . count($report['errors']) . '.';
                    $errors = array_merge($errors, $report['errors']);
                } catch (Throwable $e) {
                    $errors[] = $e->getMessage();
                }
            }
        } elseif ($action === 'apply_schemas') {
            $categoryIds = array_values(array_unique(array_filter(array_map(
                static fn($value): string => (string)$value,
                (array)($_POST['apply_category_ids'] ?? [])
            ))));
            if (!$categoryIds) {
                $errors[] = 'Выберите хотя бы один шаблон для применения.';
            } elseif (count($categoryIds) > 50) {
                $errors[] = 'За один запуск можно применить не более 50 шаблонов.';
            } else {
                @set_time_limit(300);
                $applier = new PropertySchemaApplier();
                foreach ($categoryIds as $categoryId) {
                    $schema = preg_match('/^[a-zA-Z0-9_-]{1,100}$/', $categoryId)
                        ? $schemaStore->getByKey($categoryId)
                        : null;
                    if (!$schema) {
                        $errors[] = 'Шаблон категории с ключом ' . $categoryId . ' не найден.';
                        continue;
                    }
                    $categoryProducts = [];
                    foreach ($candidateStore->all() as $found) {
                        if ((string)($found['classification']['category_id'] ?? '') === $categoryId) {
                            $categoryProducts[] = (array)$found['product'];
                        }
                    }
                    try {
                        $iblockIds = array_values(array_unique(array_map(
                            static fn(array $product): int => (int)$product['IBLOCK_ID'],
                            $categoryProducts
                        )));
                        $schema['properties'] = $schemaGenerator->normalizeProperties(
                            (array)$schema['properties'],
                            $iblockIds,
                            (string)$schema['category_name']
                        );
                        $schemaStore->putByKey($categoryId, $schema);
                        $report = $applier->apply($schema, $categoryProducts, (int)$USER->GetID());
                        $schema['last_apply_report'] = $report;
                        $schemaStore->putByKey($categoryId, $schema);
                        $successes[] = 'Категория «' . $schema['category_name'] . '»: создано '
                            . count($report['created']) . ', уже существует ' . count($report['existing'])
                            . ', привязок ' . count($report['linked']) . ', ошибок ' . count($report['errors']) . '.';
                        $errors = array_merge($errors, $report['errors']);
                    } catch (Throwable $e) {
                        $errors[] = 'Категория «' . $schema['category_name'] . '»: ' . $e->getMessage();
                    }
                }
            }
        } elseif ($action === 'save_schema') {
            $categoryId = (string)($_POST['category_id'] ?? '');
            $schema = preg_match('/^[a-zA-Z0-9_-]{1,100}$/', $categoryId)
                ? $schemaStore->getByKey($categoryId)
                : null;
            if (!$schema) {
                $errors[] = 'Шаблон категории не найден.';
            } else {
                try {
                    $properties = [];
                    foreach ((array)($_POST['properties'] ?? []) as $property) {
                        if (!is_array($property) || empty($property['enabled'])) {
                            continue;
                        }
                        $properties[] = $property;
                    }
                    $iblockIds = [];
                    foreach ($candidateStore->all() as $found) {
                        if ((string)($found['classification']['category_id'] ?? '') === $categoryId) {
                            $iblockIds[(int)$found['product']['IBLOCK_ID']] = true;
                        }
                    }
                    $schema['properties'] = $schemaGenerator->normalizeProperties(
                        $properties,
                        array_map('intval', array_keys($iblockIds)),
                        (string)$schema['category_name']
                    );
                    $schema['edited_manually'] = true;
                    $schema['updated_at'] = date('c');
                    $schemaStore->putByKey($categoryId, $schema);
                    $successes[] = 'Шаблон категории «' . $schema['category_name'] . '» сохранён в черновике.';
                } catch (Throwable $e) {
                    $errors[] = $e->getMessage();
                }
            }
        } elseif (str_starts_with($action, 'delete_schema:')) {
            $categoryId = substr($action, strlen('delete_schema:'));
            $schema = preg_match('/^[a-zA-Z0-9_-]{1,100}$/', $categoryId)
                ? $schemaStore->getByKey($categoryId)
                : null;
            if ($schema) {
                $schemaStore->removeByKey($categoryId);
                $successes[] = 'Шаблон категории «' . $schema['category_name'] . '» удалён из черновика.';
            }
        } elseif ($action === 'save_ai_settings') {
            try {
                $newEndpoint = $hasEnvironmentEndpoint
                    ? $aiEndpoint
                    : trim((string)($_POST['ai_endpoint'] ?? OpenAiCompatibleClient::DEFAULT_ENDPOINT));
                $newModel = $hasEnvironmentModel
                    ? $aiModel
                    : trim((string)($_POST['ai_model'] ?? OpenAiCompatibleClient::DEFAULT_MODEL));
                OpenAiCompatibleClient::validateEndpoint($newEndpoint);
                if ($newModel === '' || mb_strlen($newModel) > 100) {
                    throw new InvalidArgumentException('Укажите модель ИИ длиной до 100 символов.');
                }
                $newRequestDelayMs = filter_var(
                    $_POST['ai_request_delay_ms'] ?? 1000,
                    FILTER_VALIDATE_INT,
                    ['options' => ['min_range' => 0, 'max_range' => 60000]]
                );
                if ($newRequestDelayMs === false) {
                    throw new InvalidArgumentException('Пауза между запросами должна быть целым числом от 0 до 60000 мс.');
                }

                if (!$hasEnvironmentEndpoint) {
                    Option::set($moduleId, 'ai_endpoint', $newEndpoint);
                    $aiEndpoint = $newEndpoint;
                }
                if (!$hasEnvironmentModel) {
                    Option::set($moduleId, 'ai_model', $newModel);
                    $aiModel = $newModel;
                }
                Option::set($moduleId, 'ai_request_delay_ms', $newRequestDelayMs);
                $aiRequestDelayMs = $newRequestDelayMs;
                if (!$hasEnvironmentKey) {
                    if (!empty($_POST['remove_ai_api_key'])) {
                        Option::delete($moduleId, 'ai_api_key');
                        $aiApiKey = '';
                    } else {
                        $newKey = trim((string)($_POST['ai_api_key'] ?? ''));
                        if ($newKey !== '') {
                            Option::set($moduleId, 'ai_api_key', $newKey);
                            $aiApiKey = $newKey;
                        }
                    }
                }
                $successes[] = 'Настройки ИИ сохранены.';
            } catch (Throwable $e) {
                $errors[] = $e->getMessage();
            }
        } elseif (str_starts_with($action, 'update_category:')) {
            $productId = (int)substr($action, strlen('update_category:'));
            $found = $candidateStore->get($productId);
            if (!$found) {
                $errors[] = 'Черновик товара #' . $productId . ' не найден.';
            } else {
                try {
                    $categoryNames = (array)($_POST['category_names'] ?? []);
                    $found['classification'] = $classifier->classifyManually(
                        (string)($categoryNames[$productId] ?? ''),
                        (array)$found['product']
                    );
                    $found['updated_at'] = date('c');
                    $candidateStore->put($productId, $found);
                    $successes[] = 'Категория товара «' . $found['product']['NAME'] . '» исправлена в черновике.';
                } catch (Throwable $e) {
                    $errors[] = $e->getMessage();
                }
            }
        } elseif ($action === 'classify_ai') {
            $selectedIds = array_values(array_unique(array_filter(array_map('intval', (array)($_POST['ai_product_ids'] ?? [])))));
            if ($aiApiKey === '') {
                $errors[] = 'Сначала укажите API-ключ ИИ в настройках.';
            } elseif (!$selectedIds) {
                $errors[] = 'Выберите нераспознанные товары для обработки ИИ.';
            } elseif (count($selectedIds) > 200) {
                $errors[] = 'За один запуск ИИ можно обработать не более 200 товаров.';
            } else {
                @set_time_limit(1200);
                try {
                    $aiClient = new OpenAiCompatibleClient($aiApiKey, $aiEndpoint, $aiModel, $aiRequestDelayMs);
                    $aiClassifier = new AiProductCategoryClassifier($aiClient, $classifier);
                    $completedRequests = 0;
                    foreach ($selectedIds as $productId) {
                        $found = $candidateStore->get($productId);
                        if (!$found || empty($found['classification']['needs_ai'])) {
                            $errors[] = 'Товар #' . $productId . ' уже имеет категорию или отсутствует в черновике.';
                            continue;
                        }
                        if ($completedRequests > 0) {
                            usleep($aiClient->getRequestIntervalMicroseconds());
                        }
                        $completedRequests++;
                        try {
                            $found['classification'] = $aiClassifier->classify(
                                (array)$found['product'],
                                (string)$found['section_path']
                            );
                            $found['ai_model'] = $aiModel;
                            $found['updated_at'] = date('c');
                            $candidateStore->put($productId, $found);
                            $successes[] = 'ИИ определил категорию товара «' . $found['product']['NAME'] . '».';
                        } catch (Throwable $e) {
                            $errors[] = 'Товар «' . $found['product']['NAME'] . '»: ' . $e->getMessage();
                            if (in_array((int)$e->getCode(), [401, 402, 403, 429], true)) {
                                break;
                            }
                        }
                    }
                } catch (Throwable $e) {
                    $errors[] = $e->getMessage();
                }
            }
        } elseif ($action === 'clear') {
            $candidateStore->clear();
            $successes[] = 'Черновик классификации очищен. Товары и разделы не изменены.';
        } elseif ($action === 'classify') {
            $selectedIds = array_values(array_unique(array_filter(array_map('intval', (array)($_POST['product_ids'] ?? [])))));
            if (!$selectedIds) {
                $errors[] = 'Выберите хотя бы один товар.';
            } elseif (count($selectedIds) > 200) {
                $errors[] = 'За один запуск можно классифицировать не более 200 товаров.';
            } else {
                @set_time_limit(300);
                foreach ($selectedIds as $productId) {
                    $product = $productsRepository->getProduct($productId, 'all');
                    if (!$product) {
                        $errors[] = 'Товар #' . $productId . ' не найден или неактивен.';
                        continue;
                    }
                    try {
                        $sectionPath = $productsRepository->getSectionPath(
                            (int)$product['IBLOCK_ID'],
                            (int)$product['SECTION_ID']
                        );
                        $candidateStore->put($productId, [
                            'product' => $product,
                            'section_path' => $sectionPath,
                            'classification' => $classifier->classify($product, $sectionPath),
                            'created_at' => date('c'),
                        ]);
                        $successes[] = 'Товар «' . $product['NAME'] . '» добавлен в черновик классификации.';
                    } catch (Throwable $e) {
                        $errors[] = 'Товар «' . $product['NAME'] . '»: ' . $e->getMessage();
                    }
                }
            }
        }
    }

    $_SESSION[$sessionKey . '_FLASH'] = [
        'errors' => $errors,
        'successes' => $successes,
    ];
    $redirectTab = match (true) {
        $action === 'classify' => 'classification',
        $action === 'save_ai_settings' => 'settings',
        in_array($action, ['save_values', 'apply_values', 'delete_values', 'bulk_apply_values', 'bulk_delete_values'], true) => 'publish',
        $action === 'clear_values' => 'values',
        $action === 'save_schema' || str_starts_with($action, 'delete_schema:') => 'schemas',
        default => $activeTab,
    };
    $redirectUrl = $APPLICATION->GetCurPage() . '?' . http_build_query(array_merge(
        ['entity' => 'properties', 'lang' => LANGUAGE_ID, 'tab' => $redirectTab],
        array_filter($criteria, static fn($value): bool => $value !== '')
    ));
    $redirectAnchor = $redirectTab === 'classification' && $candidateStore->all()
        ? '#lpp-results'
        : ($redirectTab === 'schemas' ? '#lpp-schemas' : ($redirectTab === 'values' ? '#lpp-values' : ($redirectTab === 'publish' ? '#lpp-publish' : '')));
    LocalRedirect($redirectUrl . $redirectAnchor);
    exit;
}

if (isset($_SESSION[$sessionKey . '_FLASH'])) {
    $flash = (array)$_SESSION[$sessionKey . '_FLASH'];
    $errors = array_merge($errors, (array)($flash['errors'] ?? []));
    $successes = array_merge($successes, (array)($flash['successes'] ?? []));
    unset($_SESSION[$sessionKey . '_FLASH']);
}
if (!empty($_SESSION[$sessionKey . '_QUEUE_ERRORS'])) {
    $errors = array_merge($errors, (array)$_SESSION[$sessionKey . '_QUEUE_ERRORS']);
    unset($_SESSION[$sessionKey . '_QUEUE_ERRORS']);
}
if (!empty($_SESSION[$sessionKey . '_SCHEMA_QUEUE_ERRORS'])) {
    $errors = array_merge($errors, (array)$_SESSION[$sessionKey . '_SCHEMA_QUEUE_ERRORS']);
    unset($_SESSION[$sessionKey . '_SCHEMA_QUEUE_ERRORS']);
}
if (!empty($_SESSION[$sessionKey . '_VALUE_QUEUE_ERRORS'])) {
    $errors = array_merge($errors, (array)$_SESSION[$sessionKey . '_VALUE_QUEUE_ERRORS']);
    unset($_SESSION[$sessionKey . '_VALUE_QUEUE_ERRORS']);
}

if (!in_array($criteria['classification_mode'], ['pending', 'classified', 'all'], true)) {
    $criteria['classification_mode'] = 'pending';
}
$repositoryCriteria = $criteria;
if ($activeTab === 'products') {
    $classifiedIds = array_map('intval', array_keys($candidateStore->all()));
    if ($criteria['classification_mode'] === 'pending') {
        $repositoryCriteria['exclude_ids'] = $classifiedIds;
    } elseif ($criteria['classification_mode'] === 'classified') {
        $repositoryCriteria['include_ids'] = $classifiedIds;
    }
}

$totalProducts = $productsRepository->countProducts($repositoryCriteria);
$pageCount = max(1, (int)ceil($totalProducts / 100));
if ($criteria['page'] > $pageCount) {
    $criteria['page'] = $pageCount;
}
$actionUrl = $APPLICATION->GetCurPage() . '?' . http_build_query(array_merge(
    ['entity' => 'properties', 'lang' => LANGUAGE_ID, 'tab' => $activeTab],
    array_filter($criteria, static fn($value): bool => $value !== '')
));
$products = $productsRepository->getProducts($repositoryCriteria);
$sectionPaths = [];
foreach ($products as $product) {
    $sectionPaths[(int)$product['ID']] = $productsRepository->getSectionPath(
        (int)$product['IBLOCK_ID'],
        (int)$product['SECTION_ID']
    );
}
$foundProducts = $candidateStore->all();
if (!in_array($criteria['category_filter'], ['pending', 'classified', 'all'], true)) {
    $criteria['category_filter'] = 'pending';
}
$displayedProducts = [];
$displayedNeedsAi = 0;
foreach ($foundProducts as $productId => $found) {
    $needsAi = !empty($found['classification']['needs_ai']);
    if ($criteria['category_filter'] === 'pending' && !$needsAi) {
        continue;
    }
    if ($criteria['category_filter'] === 'classified' && $needsAi) {
        continue;
    }
    $displayedProducts[$productId] = $found;
    if ($needsAi) {
        $displayedNeedsAi++;
    }
}
$categoryStats = [];
$sourceStats = ['rules' => 0, 'manual' => 0, 'ai' => 0];
$needsAi = 0;
foreach ($foundProducts as $found) {
    $classification = (array)($found['classification'] ?? []);
    $categoryName = (string)($classification['category_name'] ?? 'Не определена');
    $categoryStats[$categoryName] = ($categoryStats[$categoryName] ?? 0) + 1;
    if (!empty($classification['needs_ai'])) {
        $needsAi++;
    } else {
        $source = (string)($classification['source'] ?? 'rules');
        if (!isset($sourceStats[$source])) {
            $source = 'rules';
        }
        $sourceStats[$source]++;
    }
}
arsort($categoryStats);
$schemaCategories = [];
foreach ($foundProducts as $found) {
    $classification = (array)($found['classification'] ?? []);
    $categoryId = (string)($classification['category_id'] ?? '');
    if ($categoryId === '' || !empty($classification['needs_ai'])) {
        continue;
    }
    if (!isset($schemaCategories[$categoryId])) {
        $schemaCategories[$categoryId] = [
            'id' => $categoryId,
            'name' => (string)$classification['category_name'],
            'count' => 0,
        ];
    }
    $schemaCategories[$categoryId]['count']++;
}
uasort($schemaCategories, static fn(array $a, array $b): int => strcmp($a['name'], $b['name']));
$propertySchemas = $schemaStore->all();
$appliedSchemas = array_filter(
    $propertySchemas,
    static fn(array $schema): bool => !empty($schema['last_apply_report'])
);
$valueCategoryId = (string)($_GET['value_category'] ?? '');
if (!isset($appliedSchemas[$valueCategoryId])) {
    $valueCategoryId = $appliedSchemas ? (string)array_key_first($appliedSchemas) : '';
}
$valueProducts = [];
if ($valueCategoryId !== '') {
    foreach ($foundProducts as $productId => $found) {
        if ((string)($found['classification']['category_id'] ?? '') === $valueCategoryId) {
            $valueProducts[$productId] = (array)$found['product'];
        }
    }
}
$valueDrafts = $valueStore->all();
if (!in_array($criteria['value_status'], ['pending', 'applied', 'all'], true)) {
    $criteria['value_status'] = 'pending';
}
$isDraftApplied = static function (array $draft): bool {
    $report = $draft['last_apply_report'] ?? null;
    return is_array($report) && empty($report['errors'])
        && (!empty($report['written']) || !empty($report['existing']));
};
if ($criteria['value_status'] !== 'all') {
    $valueProducts = array_filter($valueProducts, function (array $product) use ($valueDrafts, $isDraftApplied, $criteria): bool {
        $draft = $valueDrafts[(int)$product['ID']] ?? null;
        $applied = is_array($draft) && $isDraftApplied($draft);

        return $criteria['value_status'] === 'applied' ? $applied : !$applied;
    });
}
$publishProducts = array_filter(
    $valueProducts,
    static fn(array $product): bool => isset($valueDrafts[(int)$product['ID']])
);

$branches = defined('CATALOG_BRANCHES') ? constant('CATALOG_BRANCHES') : [
    'vaz' => ['id' => 55, 'name' => 'ВАЗ'],
    'inomarki' => ['id' => 56, 'name' => 'Иномарки'],
    'maslo' => ['id' => 57, 'name' => 'Масла и технические жидкости'],
];
$buildPageUrl = static function (int $pageNumber) use ($APPLICATION, $criteria, $activeTab): string {
    return $APPLICATION->GetCurPage() . '?' . http_build_query(array_merge(
        ['entity' => 'properties', 'lang' => LANGUAGE_ID, 'tab' => $activeTab],
        $criteria,
        ['page' => $pageNumber]
    ));
};
$buildTabUrl = static function (string $tab) use ($APPLICATION, $criteria, $valueCategoryId): string {
    $parameters = array_merge(
        ['entity' => 'properties', 'lang' => LANGUAGE_ID, 'tab' => $tab],
        array_filter($criteria, static fn($value): bool => $value !== '')
    );
    if (in_array($tab, ['values', 'publish'], true) && $valueCategoryId !== '') {
        $parameters['value_category'] = $valueCategoryId;
    }

    return $APPLICATION->GetCurPage() . '?' . http_build_query($parameters);
};

$APPLICATION->SetTitle('Категории и свойства товаров');
require_once $_SERVER['DOCUMENT_ROOT'] . '/bitrix/modules/main/include/prolog_admin_after.php';

if ($errors) {
    CAdminMessage::ShowMessage([
        'MESSAGE' => implode('<br>', array_map($h, $errors)),
        'TYPE' => 'ERROR',
        'HTML' => true,
    ]);
}
if ($successes) {
    $message = count($successes) > 5
        ? 'Черновик классификации обновлён: ' . count($successes) . ' операций.'
        : implode('<br>', array_map($h, $successes));
    CAdminMessage::ShowMessage([
        'MESSAGE' => $message,
        'TYPE' => 'OK',
        'HTML' => true,
    ]);
}
?>
<style>
.lpp-panel { background: #fff; border: 1px solid #d7e0e8; border-radius: 4px; padding: 18px; margin-bottom: 18px; }
.lpp-panel h2 { margin: 0 0 12px; font-size: 18px; }
.lpp-muted { color: #667482; }
.lpp-toolbar { display: flex; align-items: center; flex-wrap: wrap; gap: 10px; margin: 12px 0; }
.lpp-note { padding: 10px 12px; background: #fff8db; border-left: 3px solid #e5b943; margin-bottom: 14px; }
.lpp-stats { display: flex; flex-wrap: wrap; gap: 8px; margin: 12px 0; }
.lpp-stat { padding: 6px 10px; border: 1px solid #d7e0e8; border-radius: 3px; background: #f7f9fb; }
.lpp-confidence--high { color: #25733a; }
.lpp-confidence--medium { color: #8a6500; }
.lpp-confidence--review { color: #a33; }
.lpp-tabs { display: flex; flex-wrap: wrap; gap: 6px; margin: 0 0 18px; border-bottom: 1px solid #c8d4dc; }
.lpp-tab { display: block; padding: 10px 16px; border: 1px solid #c8d4dc; border-bottom: 0; border-radius: 4px 4px 0 0; background: #eef3f6; color: #405766; text-decoration: none; }
.lpp-tab:hover { background: #fff; color: #1f4156; }
.lpp-tab--active { background: #fff; color: #1f4156; font-weight: 600; margin-bottom: -1px; padding-bottom: 11px; }
</style>
<link rel="stylesheet" href="/local/modules/lider.sectionimages/admin/module.css?v=1.13.0">

<div class="lpp-tabs">
    <?php foreach (['products' => 'Товары', 'classification' => '1. Категории', 'schemas' => '2. Свойства', 'values' => '3. Генерация', 'publish' => '4. Публикация', 'settings' => 'Настройки'] as $tab => $label): ?>
        <a class="lpp-tab<?= $activeTab === $tab ? ' lpp-tab--active' : '' ?>" href="<?= $h($buildTabUrl($tab)) ?>" <?= $activeTab === $tab ? 'aria-current="page"' : '' ?>><?= $h($label) ?></a>
    <?php endforeach; ?>
</div>

<?php if ($activeTab === 'classification'): ?>
<div class="lpp-note">
    <strong>Этап 1 — только черновик категорий.</strong> Сначала применяются правила, затем выбранные нераспознанные товары можно отдельно передать ИИ.
    Категорию любого товара можно исправить вручную. Товары не перемещаются, свойства и их значения не создаются и не изменяются. Обработанные карточки остаются в списке для следующих этапов — повторный поиск категории им не нужен.
</div>
<?php endif; ?>

<?php if ($activeTab === 'settings'): ?>
<div class="lpp-panel">
    <h2>Настройки ИИ</h2>
    <p class="lpp-muted">Поддерживается OpenAI-совместимый Chat Completions API. Запросы отправляются только по кнопке для выбранных нераспознанных товаров, не более 200 за запуск. Для Kimi Tier 0 рекомендуется пауза 21000 мс, для Tier 1 — 1000 мс.</p>
    <form method="post" action="<?= $h($actionUrl) ?>">
        <?= bitrix_sessid_post() ?>
        <input type="hidden" name="action" value="save_ai_settings">
        <div class="lpp-toolbar">
            <label for="lpp-ai-endpoint">Endpoint</label>
            <input class="adm-input" id="lpp-ai-endpoint" type="url" name="ai_endpoint" value="<?= $h($aiEndpoint) ?>" size="60" maxlength="500" <?= $hasEnvironmentEndpoint ? 'readonly' : '' ?>>
            <label for="lpp-ai-model">Модель</label>
            <input class="adm-input" id="lpp-ai-model" type="text" name="ai_model" value="<?= $h($aiModel) ?>" size="22" maxlength="100" <?= $hasEnvironmentModel ? 'readonly' : '' ?>>
            <label for="lpp-ai-delay">Пауза, мс</label>
            <input class="adm-input" id="lpp-ai-delay" type="number" name="ai_request_delay_ms" value="<?= (int)$aiRequestDelayMs ?>" min="0" max="60000" step="100" style="width:100px">
        </div>
        <?php if ($hasEnvironmentKey): ?>
            <p class="lpp-muted">API-ключ задан через серверную переменную <code>OPENAI_API_KEY</code>.</p>
        <?php else: ?>
            <div class="lpp-toolbar">
                <label for="lpp-ai-key">Новый API-ключ</label>
                <input class="adm-input" id="lpp-ai-key" type="password" name="ai_api_key" value="" autocomplete="new-password" size="45">
                <span class="lpp-muted"><?= $aiApiKey !== '' ? 'Ключ сохранён. Оставьте поле пустым, чтобы не менять его.' : 'Ключ ещё не задан.' ?></span>
                <?php if ($aiApiKey !== ''): ?>
                    <label><input type="checkbox" name="remove_ai_api_key" value="Y"> удалить сохранённый ключ</label>
                <?php endif; ?>
            </div>
        <?php endif; ?>
        <?php if ($hasEnvironmentEndpoint || $hasEnvironmentModel): ?>
            <p class="lpp-muted">Параметры только для чтения заданы переменными окружения <code>OPENAI_CHAT_COMPLETIONS_URL</code> и <code>OPENAI_MODEL</code>.</p>
        <?php endif; ?>
        <input class="adm-btn" type="submit" value="Сохранить настройки ИИ">
    </form>
</div>
<?php endif; ?>

<?php if ($activeTab === 'classification'): ?>
<?php if ($foundProducts): ?>
    <div class="lpp-panel" id="lpp-results">
        <h2>Черновик классификации <span class="lpp-muted">(<?= count($foundProducts) ?>)</span></h2>
        <p class="lpp-muted">
            По правилам: <?= $sourceStats['rules'] ?>; исправлено вручную: <?= $sourceStats['manual'] ?>;
            обработано ИИ: <?= $sourceStats['ai'] ?>; ожидает ИИ или проверки: <?= $needsAi ?>.
        </p>
        <form method="get" action="<?= $h($APPLICATION->GetCurPage()) ?>" class="lpp-toolbar">
            <input type="hidden" name="entity" value="properties">
            <input type="hidden" name="lang" value="<?= $h(LANGUAGE_ID) ?>">
            <input type="hidden" name="tab" value="classification">
            <label for="lpp-category-filter">Показать</label>
            <select class="adm-input" id="lpp-category-filter" name="category_filter" onchange="this.form.submit()">
                <option value="pending" <?= $criteria['category_filter'] === 'pending' ? 'selected' : '' ?>>Ожидают обработки</option>
                <option value="classified" <?= $criteria['category_filter'] === 'classified' ? 'selected' : '' ?>>Уже определены</option>
                <option value="all" <?= $criteria['category_filter'] === 'all' ? 'selected' : '' ?>>Все позиции</option>
            </select>
            <noscript><input class="adm-btn" type="submit" value="Показать"></noscript>
        </form>
        <div class="lpp-stats">
            <?php foreach ($categoryStats as $categoryName => $count): ?>
                <span class="lpp-stat"><?= $h($categoryName) ?>: <strong><?= (int)$count ?></strong></span>
            <?php endforeach; ?>
        </div>
        <div class="lpp-toolbar">
            <form method="post" action="<?= $h($actionUrl) ?>">
                <?= bitrix_sessid_post() ?>
                <input type="hidden" name="action" value="clear">
                <input class="adm-btn" type="submit" value="Очистить черновик">
            </form>
            <?php if ($displayedNeedsAi > 0): ?>
                <button class="adm-btn" type="button" id="lpp-select-ai">Выбрать нераспознанные</button>
                <button class="adm-btn" type="button" id="lpp-unselect-ai">Снять выбор ИИ</button>
            <?php endif; ?>
        </div>
        <form method="post" action="<?= $h($actionUrl) ?>#lpp-results" id="lpp-draft-form"
              data-queue-url="/local/modules/lider.sectionimages/admin/property_queue.php?lang=<?= LANGUAGE_ID ?>"
              data-request-delay="<?= (int)$aiRequestDelayMs ?>">
            <?= bitrix_sessid_post() ?>
            <div id="lpp-ai-queue" style="display:none;margin:12px 0">
                <strong id="lpp-ai-queue-title">Подготовка очереди…</strong>
                <progress id="lpp-ai-queue-progress" value="0" max="100" style="display:block;width:100%;height:20px;margin:8px 0"></progress>
                <div class="lpp-muted" id="lpp-ai-queue-status" aria-live="polite"></div>
            </div>
            <div class="lpp-toolbar">
                <button class="adm-btn" type="submit" name="action" value="save_categories">Сохранить исправленные категории</button>
                <?php if ($displayedNeedsAi > 0): ?>
                    <button class="adm-btn adm-btn-green" id="lpp-ai-submit" type="submit" name="action" value="classify_ai"
                            <?= $aiApiKey === '' ? 'disabled' : '' ?>>
                        Обработать ИИ выбранные (до 200)
                    </button>
                    <span class="lpp-muted">Для выбора доступны только товары без категории. Результат ИИ остаётся черновиком и требует проверки. Текущая пауза между запросами: <?= (int)$aiRequestDelayMs ?> мс; при HTTP 429 выполняется повтор через 65 секунд.</span>
                <?php else: ?>
                    <span class="lpp-muted">Все категории определены. Обработка ИИ не требуется; список сохраняется для вкладок «2. Свойства» и «3. Значения».</span>
                <?php endif; ?>
            </div>
            <?php if (!$displayedProducts): ?>
                <p>В этом режиме позиций нет. Выберите «Уже определены», чтобы увидеть обработанные карточки, или перейдите к шаблонам на вкладке «2. Свойства».</p>
            <?php else: ?>
            <table class="adm-list-table" style="width:100%;margin-top:14px">
                <thead>
                <tr class="adm-list-table-header">
                    <td style="width:35px"></td>
                    <td>Товар</td>
                    <td style="width:17%">Текущий раздел</td>
                    <td style="width:22%">Категория</td>
                    <td style="width:15%">Основание</td>
                    <td style="width:13%">Исходные данные</td>
                    <td style="width:130px">Надёжность</td>
                    <td style="width:70px">ID</td>
                </tr>
                </thead>
                <tbody>
                <?php foreach ($displayedProducts as $productId => $found): ?>
                    <?php $product = (array)$found['product']; ?>
                    <?php $classification = (array)$found['classification']; ?>
                    <tr data-product-row="<?= (int)$productId ?>">
                        <td>
                            <?php if (!empty($classification['needs_ai'])): ?>
                                <input class="lpp-ai-checkbox" type="checkbox" name="ai_product_ids[]" value="<?= (int)$productId ?>">
                            <?php endif; ?>
                        </td>
                        <td>
                            <a href="<?= $h($product['URL']) ?>" target="_blank" rel="noopener"><?= $h($product['NAME']) ?></a><br>
                            <span class="lpp-muted"><?= $h(trim($product['BRAND'] . ' ' . $product['ARTICLE'])) ?></span>
                        </td>
                        <td><?= $h($found['section_path']) ?></td>
                        <td>
                            <input class="adm-input lpp-category-input" type="text" name="category_names[<?= (int)$productId ?>]"
                                   value="<?= $h($classification['category_name']) ?>" list="lpp-category-names" maxlength="100" style="width:100%;min-width:180px">
                            <button class="adm-btn" type="submit" name="action" value="update_category:<?= (int)$productId ?>" style="margin-top:5px">Сохранить категорию</button>
                        </td>
                        <td data-role="matched-by"><?= $h($classification['matched_by']) ?></td>
                        <td><?= $h($classification['input_mode']) ?></td>
                        <td data-role="confidence" class="lpp-confidence--<?= $h($classification['confidence']) ?>"><?= $h($classification['confidence_label']) ?></td>
                        <td><?= (int)$productId ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
            <?php endif; ?>
        </form>
        <datalist id="lpp-category-names">
            <?php foreach ($classifier->getCategories() as $categoryName): ?>
                <option value="<?= $h($categoryName) ?>">
            <?php endforeach; ?>
        </datalist>
    </div>
<?php endif; ?>
<?php endif; ?>

<?php if ($activeTab === 'schemas'): ?>
<div class="lpp-panel" id="lpp-schemas">
    <h2>Этап 2 — шаблоны свойств</h2>
    <p class="lpp-muted">ИИ предложит свойства по пяти товарам-примером и существующим определениям инфоблоков. Генерация и редактирование изменяют только черновик; свойства в инфоблоках не создаются.</p>
    <?php if (!$schemaCategories): ?>
        <p>Сначала классифицируйте товары на первом этапе.</p>
    <?php else: ?>
        <form id="lpp-schema-generator"
              data-queue-url="/local/modules/lider.sectionimages/admin/property_schema_queue.php?lang=<?= LANGUAGE_ID ?>"
              data-request-delay="<?= (int)$aiRequestDelayMs ?>">
            <?= bitrix_sessid_post() ?>
            <div id="lpp-schema-queue" style="display:none;margin:12px 0">
                <strong id="lpp-schema-queue-title">Подготовка генерации…</strong>
                <progress id="lpp-schema-queue-progress" value="0" max="100" style="display:block;width:100%;height:20px;margin:8px 0"></progress>
                <div class="lpp-muted" id="lpp-schema-queue-status" aria-live="polite"></div>
            </div>
            <div class="lpp-toolbar">
                <button class="adm-btn adm-btn-green" id="lpp-schema-submit" type="submit" <?= $aiApiKey === '' ? 'disabled' : '' ?>>Сформировать шаблоны (до 50 категорий)</button>
                <button class="adm-btn" id="lpp-schema-select-first" type="button">Выбрать первые 50</button>
                <button class="adm-btn" id="lpp-schema-select-none" type="button">Снять выбор</button>
            </div>
            <div class="lpp-stats">
                <?php foreach ($schemaCategories as $category): ?>
                    <label class="lpp-stat">
                        <input class="lpp-schema-category" type="checkbox" value="<?= $h($category['id']) ?>">
                        <?= $h($category['name']) ?> (<?= (int)$category['count'] ?>)
                        <span class="lpp-muted" data-schema-status-id="<?= $h($category['id']) ?>">
                            <?= isset($propertySchemas[$category['id']]) ? '· шаблон готов' : '' ?>
                        </span>
                    </label>
                <?php endforeach; ?>
            </div>
        </form>
    <?php endif; ?>
</div>

<?php if ($propertySchemas): ?>
    <div class="lpp-panel" id="lpp-apply-schemas">
        <h2>Создание свойств в инфоблоках</h2>
        <p class="lpp-muted">Выбранные шаблоны будут применены к инфоблокам товаров категории. Новые свойства и варианты списков будут созданы, существующие не изменятся. Значения товаров не заполняются. За запуск доступно до 50 шаблонов.</p>
        <form method="post" action="<?= $h($actionUrl) ?>#lpp-apply-schemas" id="lpp-apply-form"
              onsubmit="return confirm('Создать отсутствующие свойства и привязки по выбранным шаблонам? Это действие изменит структуру инфоблоков, но не значения товаров.')">
            <?= bitrix_sessid_post() ?>
            <input type="hidden" name="action" value="apply_schemas">
            <div class="lpp-stats">
                <?php foreach ($propertySchemas as $categoryId => $schema): ?>
                    <label class="lpp-stat">
                        <input type="checkbox" name="apply_category_ids[]" value="<?= $h($categoryId) ?>" <?= empty($schema['properties']) ? 'disabled' : '' ?>>
                        <?= $h($schema['category_name']) ?> (<?= count($schema['properties']) ?>)
                        <?php if (!empty($schema['last_apply_report']['applied_at'])): ?>
                            <span class="lpp-muted">· уже применялся</span>
                        <?php endif; ?>
                    </label>
                <?php endforeach; ?>
            </div>
            <input class="adm-btn adm-btn-green" type="submit" value="Создать выбранные свойства" <?= !array_filter($propertySchemas, static fn(array $schema): bool => !empty($schema['properties'])) ? 'disabled' : '' ?>>
        </form>
    </div>
<?php endif; ?>

<?php foreach ($propertySchemas as $categoryId => $schema): ?>
    <div class="lpp-panel lpp-schema-card">
        <h2>Шаблон: <?= $h($schema['category_name']) ?> <span class="lpp-muted">(<?= count($schema['properties']) ?>)</span></h2>
        <p class="lpp-muted">
            Черновик<?= !empty($schema['edited_manually']) ? ', отредактирован вручную' : ' сформирован ИИ' ?>.
            Совпадения с существующими свойствами показаны справа. Создание выполняется только через отдельную форму выше.
        </p>
        <?php if (!empty($schema['last_apply_report'])): ?>
            <?php $applyReport = $schema['last_apply_report']; ?>
            <details style="margin-bottom:14px">
                <summary>Отчёт применения: создано <?= count($applyReport['created']) ?>, существует <?= count($applyReport['existing']) ?>, привязок <?= count($applyReport['linked']) ?>, ошибок <?= count($applyReport['errors']) ?></summary>
                <?php foreach (['created' => 'Созданные свойства', 'existing' => 'Уже существующие свойства', 'linked' => 'Новые привязки', 'errors' => 'Ошибки'] as $reportKey => $reportTitle): ?>
                    <?php if ($applyReport[$reportKey]): ?>
                        <h3><?= $h($reportTitle) ?></h3>
                        <ul<?= $reportKey === 'errors' ? ' style="color:#a33"' : '' ?>>
                            <?php foreach ($applyReport[$reportKey] as $reportLine): ?>
                                <li><?= $h($reportLine) ?></li>
                            <?php endforeach; ?>
                        </ul>
                    <?php endif; ?>
                <?php endforeach; ?>
            </details>
        <?php endif; ?>
        <form method="post" action="<?= $h($actionUrl) ?>#lpp-schemas" class="lpp-schema-editor" data-next-index="<?= count($schema['properties']) ?>">
            <?= bitrix_sessid_post() ?>
            <input type="hidden" name="action" value="save_schema">
            <input type="hidden" name="category_id" value="<?= $h($categoryId) ?>">
            <table class="adm-list-table" style="width:100%">
                <thead>
                <tr class="adm-list-table-header">
                    <td style="width:45px"></td>
                    <td>Название</td>
                    <td style="width:180px">Код</td>
                    <td style="width:90px">Тип</td>
                    <td style="width:90px">Единица</td>
                    <td style="width:75px">Множ.</td>
                    <td style="width:75px">Фильтр</td>
                    <td style="width:210px">Варианты списка</td>
                    <td style="width:190px">Существующее</td>
                </tr>
                </thead>
                <tbody class="lpp-schema-properties">
                <?php foreach ($schema['properties'] as $index => $property): ?>
                    <tr data-property-row>
                        <td><input type="checkbox" name="properties[<?= (int)$index ?>][enabled]" value="1" checked title="Включить в шаблон"></td>
                        <td><input class="adm-input" type="text" name="properties[<?= (int)$index ?>][name]" value="<?= $h($property['name']) ?>" maxlength="120" style="width:100%"></td>
                        <td><input class="adm-input" type="text" name="properties[<?= (int)$index ?>][code]" value="<?= $h($property['code']) ?>" maxlength="50" pattern="[A-Z][A-Z0-9_]{1,49}" style="width:100%"></td>
                        <td>
                            <select class="adm-input" name="properties[<?= (int)$index ?>][type]">
                                <?php foreach (['S' => 'Строка', 'N' => 'Число', 'L' => 'Список'] as $type => $label): ?>
                                    <option value="<?= $type ?>" <?= $property['type'] === $type ? 'selected' : '' ?>><?= $label ?></option>
                                <?php endforeach; ?>
                            </select>
                        </td>
                        <td><input class="adm-input" type="text" name="properties[<?= (int)$index ?>][unit]" value="<?= $h($property['unit']) ?>" maxlength="30" style="width:100%"></td>
                        <td style="text-align:center"><input type="checkbox" name="properties[<?= (int)$index ?>][multiple]" value="1" <?= !empty($property['multiple']) ? 'checked' : '' ?>></td>
                        <td style="text-align:center"><input type="checkbox" name="properties[<?= (int)$index ?>][filtrable]" value="1" <?= !empty($property['filtrable']) ? 'checked' : '' ?>></td>
                        <td><textarea class="adm-input" name="properties[<?= (int)$index ?>][values]" rows="2" style="width:100%" placeholder="Каждый вариант с новой строки"><?= $h(implode("\n", $property['values'])) ?></textarea></td>
                        <td>
                            <?php if ($property['existing']): ?>
                                <?php foreach ($property['existing'] as $existing): ?>
                                    <div>ИБ <?= (int)$existing['IBLOCK_ID'] ?>: <?= $h($existing['CODE']) ?> (#<?= (int)$existing['ID'] ?>)</div>
                                <?php endforeach; ?>
                            <?php else: ?>
                                <span class="lpp-muted">Новое свойство</span>
                            <?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
            <div class="lpp-toolbar">
                <button class="adm-btn lpp-add-property" type="button">Добавить свойство</button>
                <input class="adm-btn adm-btn-green" type="submit" value="Сохранить черновик шаблона">
                <span class="lpp-muted">Снимите галочку слева, чтобы исключить свойство из шаблона.</span>
            </div>
        </form>
        <form method="post" action="<?= $h($actionUrl) ?>#lpp-schemas" onsubmit="return confirm('Удалить этот шаблон из черновика? Свойства инфоблоков не изменятся.')">
            <?= bitrix_sessid_post() ?>
            <button class="adm-btn" type="submit" name="action" value="delete_schema:<?= $h($categoryId) ?>">Удалить шаблон</button>
        </form>
    </div>
<?php endforeach; ?>

<template id="lpp-property-row-template">
    <tr data-property-row>
        <td><input type="checkbox" name="properties[__INDEX__][enabled]" value="1" checked></td>
        <td><input class="adm-input" type="text" name="properties[__INDEX__][name]" maxlength="120" style="width:100%"></td>
        <td><input class="adm-input" type="text" name="properties[__INDEX__][code]" maxlength="50" pattern="[A-Z][A-Z0-9_]{1,49}" style="width:100%"></td>
        <td><select class="adm-input" name="properties[__INDEX__][type]"><option value="S">Строка</option><option value="N">Число</option><option value="L">Список</option></select></td>
        <td><input class="adm-input" type="text" name="properties[__INDEX__][unit]" maxlength="30" style="width:100%"></td>
        <td style="text-align:center"><input type="checkbox" name="properties[__INDEX__][multiple]" value="1"></td>
        <td style="text-align:center"><input type="checkbox" name="properties[__INDEX__][filtrable]" value="1" checked></td>
        <td><textarea class="adm-input" name="properties[__INDEX__][values]" rows="2" style="width:100%"></textarea></td>
        <td><span class="lpp-muted">Совпадение будет проверено при сохранении</span></td>
    </tr>
</template>
<?php endif; ?>

<?php if ($activeTab === 'values'): ?>
<div class="lpp-panel" id="lpp-values">
    <h2>Этап 3 — генерация значений</h2>
    <p class="lpp-muted">Сначала применяются правила, затем недостающие характеристики ищутся через Brave по бренду, артикулу и наименованию и передаются Kimi вместе со ссылками. Существующие значения не перезаписываются. Запись выполняется отдельной кнопкой после проверки.</p>
    <?php if (!$appliedSchemas): ?>
        <p>Сначала сформируйте и примените хотя бы один шаблон на вкладке «2. Свойства».</p>
    <?php else: ?>
        <form method="get" action="<?= $h($APPLICATION->GetCurPage()) ?>">
            <input type="hidden" name="entity" value="properties">
            <input type="hidden" name="lang" value="<?= $h(LANGUAGE_ID) ?>">
            <input type="hidden" name="tab" value="values">
            <div class="lpp-toolbar">
                <label for="lpp-value-category">Категория</label>
                <select class="adm-input" id="lpp-value-category" name="value_category" onchange="this.form.submit()">
                    <?php foreach ($appliedSchemas as $categoryId => $schema): ?>
                        <option value="<?= $h($categoryId) ?>" <?= $valueCategoryId === $categoryId ? 'selected' : '' ?>><?= $h($schema['category_name']) ?></option>
                    <?php endforeach; ?>
                </select>
                <label for="lpp-value-status">Показать</label>
                <select class="adm-input" id="lpp-value-status" name="value_status" onchange="this.form.submit()">
                    <option value="pending" <?= $criteria['value_status'] === 'pending' ? 'selected' : '' ?>>К записи</option>
                    <option value="applied" <?= $criteria['value_status'] === 'applied' ? 'selected' : '' ?>>Записанные</option>
                    <option value="all" <?= $criteria['value_status'] === 'all' ? 'selected' : '' ?>>Все черновики</option>
                </select>
                <noscript><input class="adm-btn" type="submit" value="Показать"></noscript>
            </div>
        </form>
        <form id="lpp-value-generator"
              data-queue-url="/local/modules/lider.sectionimages/admin/property_value_queue.php?lang=<?= LANGUAGE_ID ?>"
              data-request-delay="<?= (int)$aiRequestDelayMs ?>">
            <?= bitrix_sessid_post() ?>
            <input type="hidden" name="category_id" value="<?= $h($valueCategoryId) ?>">
            <div id="lpp-value-queue" style="display:none;margin:12px 0">
                <strong id="lpp-value-queue-title">Подготовка генерации…</strong>
                <progress id="lpp-value-queue-progress" value="0" max="100" style="display:block;width:100%;height:20px;margin:8px 0"></progress>
                <div class="lpp-muted" id="lpp-value-queue-status" aria-live="polite"></div>
            </div>
            <div class="lpp-toolbar">
                <button class="adm-btn adm-btn-green" id="lpp-value-submit" type="submit" <?= $aiApiKey === '' ? 'disabled' : '' ?>>Сформировать значения (до 50 товаров)</button>
                <button class="adm-btn" id="lpp-value-select-first" type="button">Выбрать первые 50</button>
                <button class="adm-btn" id="lpp-value-select-errors" type="button">Выбрать с ошибками</button>
                <button class="adm-btn" id="lpp-value-select-pending" type="button">Выбрать незавершённые</button>
                <button class="adm-btn" id="lpp-value-select-none" type="button">Снять выбор</button>
            </div>
            <table class="adm-list-table" style="width:100%">
                <thead><tr class="adm-list-table-header"><td style="width:35px"></td><td>Товар</td><td style="width:180px">Бренд</td><td style="width:180px">Артикул</td><td style="width:90px">ID</td><td style="width:160px">Черновик</td></tr></thead>
                <tbody>
                <?php foreach ($valueProducts as $productId => $product): ?>
                    <tr data-value-product-row="<?= (int)$productId ?>" data-has-error="<?= !empty($valueDrafts[$productId]['errors']) ? '1' : '0' ?>">
                        <td><input class="lpp-value-product" type="checkbox" value="<?= (int)$productId ?>"></td>
                        <td><?= $h($product['NAME']) ?></td>
                        <td><?= $h($product['BRAND']) ?></td>
                        <td><?= $h($product['ARTICLE']) ?></td>
                        <td><?= (int)$productId ?></td>
                        <td data-value-draft-status>
                            <?php if (!empty($valueDrafts[$productId]['errors'])): ?>
                                <span class="lpp-confidence--review">Есть ошибка API — повторить</span>
                            <?php elseif (isset($valueDrafts[$productId])): ?>
                                Черновик готов
                            <?php else: ?>
                                <span class="lpp-muted">Не сформирован</span>
                            <?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </form>
        <form method="post" action="<?= $h($actionUrl) ?>#lpp-values" onsubmit="return confirm('Удалить все черновики значений этой категории? Карточки товаров не изменятся.')">
            <?= bitrix_sessid_post() ?>
            <input type="hidden" name="action" value="clear_values">
            <input type="hidden" name="category_id" value="<?= $h($valueCategoryId) ?>">
            <input class="adm-btn" type="submit" value="Очистить черновики категории">
        </form>
    <?php endif; ?>
</div>
<?php endif; ?>

<?php if ($activeTab === 'publish'): ?>
<div class="lpp-panel" id="lpp-publish">
    <h2>Этап 4 — публикация значений</h2>
    <p class="lpp-muted">Здесь находятся только сформированные черновики. Выберите все или отдельные карточки и запишите значения одной операцией. Успешно записанные позиции исчезают из режима «К записи».</p>
    <form method="get" action="<?= $h($APPLICATION->GetCurPage()) ?>">
        <input type="hidden" name="entity" value="properties">
        <input type="hidden" name="lang" value="<?= $h(LANGUAGE_ID) ?>">
        <input type="hidden" name="tab" value="publish">
        <div class="lpp-toolbar">
            <label for="lpp-publish-category">Категория</label>
            <select class="adm-input" id="lpp-publish-category" name="value_category" onchange="this.form.submit()">
                <?php foreach ($appliedSchemas as $categoryId => $schema): ?>
                    <option value="<?= $h($categoryId) ?>" <?= $valueCategoryId === $categoryId ? 'selected' : '' ?>><?= $h($schema['category_name']) ?></option>
                <?php endforeach; ?>
            </select>
            <label for="lpp-publish-status">Показать</label>
            <select class="adm-input" id="lpp-publish-status" name="value_status" onchange="this.form.submit()">
                <option value="pending" <?= $criteria['value_status'] === 'pending' ? 'selected' : '' ?>>К записи</option>
                <option value="applied" <?= $criteria['value_status'] === 'applied' ? 'selected' : '' ?>>Записанные</option>
                <option value="all" <?= $criteria['value_status'] === 'all' ? 'selected' : '' ?>>Все черновики</option>
            </select>
            <noscript><input class="adm-btn" type="submit" value="Показать"></noscript>
        </div>
    </form>
    <?php $bulkDraftCount = 0; ?>
    <?php foreach ($publishProducts as $productId => $product): ?>
        <?php if (array_filter($valueDrafts[$productId]['properties'], static fn(array $property): bool => !empty($property['selected']))) $bulkDraftCount++; ?>
    <?php endforeach; ?>
    <?php if ($criteria['value_status'] === 'pending'): ?>
        <form method="post" action="<?= $h($actionUrl) ?>#lpp-publish" id="lpp-bulk-apply-form"
              onsubmit="return confirm(event.submitter && event.submitter.value === 'bulk_delete_values' ? 'Удалить выбранные черновики для повторной обработки? Карточки товаров не изменятся.' : 'Записать значения из выбранных черновиков? Уже заполненные свойства будут пропущены.')">
            <?= bitrix_sessid_post() ?>
            <input type="hidden" name="category_id" value="<?= $h($valueCategoryId) ?>">
            <div class="lpp-toolbar">
                <button class="adm-btn adm-btn-green" type="submit" name="action" value="bulk_apply_values" <?= $bulkDraftCount === 0 ? 'disabled' : '' ?>>Записать выбранные черновики</button>
                <button class="adm-btn" type="submit" name="action" value="bulk_delete_values">Удалить выбранные черновики</button>
                <button class="adm-btn" id="lpp-bulk-select-all" type="button">Выбрать все черновики</button>
                <button class="adm-btn" id="lpp-bulk-select-none" type="button">Снять выбор</button>
                <span class="lpp-muted">Готовых к записи: <?= $bulkDraftCount ?>. До 50 за запуск. Сначала сохраните ручные правки в отдельных черновиках.</span>
            </div>
        </form>
    <?php endif; ?>
</div>

<?php foreach ($publishProducts as $productId => $product): ?>
    <?php if (empty($valueDrafts[$productId])) continue; ?>
    <?php $draft = $valueDrafts[$productId]; ?>
    <?php $selectedCount = count(array_filter($draft['properties'], static fn(array $property): bool => !empty($property['selected']))); ?>
    <div class="lpp-panel">
        <h2>
            <input class="lpp-bulk-product" type="checkbox" name="apply_product_ids[]" value="<?= (int)$productId ?>"
                   form="lpp-bulk-apply-form" <?= $selectedCount === 0 ? 'disabled' : '' ?> title="Выбрать для массовой записи">
            <?= $h($product['NAME']) ?> <span class="lpp-muted">(#<?= (int)$productId ?>)</span>
        </h2>
        <form method="post" action="<?= $h($actionUrl) ?>#lpp-publish">
            <?= bitrix_sessid_post() ?>
            <input type="hidden" name="action" value="save_values">
            <input type="hidden" name="product_id" value="<?= (int)$productId ?>">
            <table class="adm-list-table" style="width:100%">
                <thead><tr class="adm-list-table-header"><td style="width:45px"></td><td>Свойство</td><td>Текущее значение</td><td style="width:28%">Предлагаемое значение</td><td style="width:18%">Источник и основание</td><td style="width:100px">Уверенность</td></tr></thead>
                <tbody>
                <?php foreach ($draft['properties'] as $code => $property): ?>
                    <tr>
                        <td style="text-align:center">
                            <?php if (!$property['existing_values']): ?>
                                <input type="checkbox" name="values[<?= $h($code) ?>][selected]" value="1" <?= !empty($property['selected']) ? 'checked' : '' ?>>
                            <?php endif; ?>
                        </td>
                        <td><?= $h($property['name']) ?><br><span class="lpp-muted"><?= $h($code) ?><?= $property['unit'] !== '' ? ', ' . $h($property['unit']) : '' ?></span></td>
                        <td><?= $property['existing_values'] ? $h(implode(', ', $property['existing_values'])) : '<span class="lpp-muted">Пусто</span>' ?></td>
                        <td>
                            <?php if ($property['existing_values']): ?>
                                <span class="lpp-muted">Не изменяется</span>
                            <?php else: ?>
                                <textarea class="adm-input" name="values[<?= $h($code) ?>][value]" rows="2" style="width:100%" placeholder="Не определено"><?= $h(is_array($property['value']) ? implode("\n", $property['value']) : (string)$property['value']) ?></textarea>
                                <?php if ($property['allowed_values']): ?>
                                    <div class="lpp-muted">Варианты: <?= $h(implode(', ', $property['allowed_values'])) ?></div>
                                <?php endif; ?>
                            <?php endif; ?>
                        </td>
                        <td>
                            <?= $h($property['source']) ?><?= $property['evidence'] !== '' ? ': ' . $h($property['evidence']) : '' ?>
                            <?php if (!empty($property['source_url'])): ?>
                                <br><a href="<?= $h($property['source_url']) ?>" target="_blank" rel="noopener noreferrer nofollow">Источник значения</a>
                            <?php endif; ?>
                        </td>
                        <td><?= $h($property['confidence']) ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
            <div class="lpp-toolbar">
                <input class="adm-btn" type="submit" value="Сохранить черновик значений">
                <span class="lpp-muted">Выбрано для записи: <?= $selectedCount ?>. Множественные значения указывайте с новой строки.</span>
            </div>
        </form>
        <form method="post" action="<?= $h($actionUrl) ?>#lpp-publish" onsubmit="return confirm('Записать выбранные значения в карточку товара? Уже заполненные свойства будут пропущены.')">
            <?= bitrix_sessid_post() ?>
            <input type="hidden" name="action" value="apply_values">
            <input type="hidden" name="product_id" value="<?= (int)$productId ?>">
            <input class="adm-btn adm-btn-green" type="submit" value="Записать выбранные значения" <?= $selectedCount === 0 ? 'disabled' : '' ?>>
            <span class="lpp-muted">Если меняли значения, сначала нажмите «Сохранить черновик значений».</span>
        </form>
        <form method="post" action="<?= $h($actionUrl) ?>#lpp-publish" onsubmit="return confirm('Удалить черновик значений этого товара? Карточка товара не изменится.')" style="margin-top:8px">
            <?= bitrix_sessid_post() ?>
            <input type="hidden" name="action" value="delete_values">
            <input type="hidden" name="product_id" value="<?= (int)$productId ?>">
            <input class="adm-btn" type="submit" value="Удалить черновик значений">
        </form>
        <?php if (!empty($draft['last_apply_report'])): ?>
            <?php $valueReport = $draft['last_apply_report']; ?>
            <details style="margin-top:12px">
                <summary>Отчёт записи: записано <?= count($valueReport['written']) ?>, уже заполнено <?= count($valueReport['existing']) ?>, ошибок <?= count($valueReport['errors']) ?></summary>
                <?php foreach (['written' => 'Записано', 'existing' => 'Уже заполнено', 'errors' => 'Ошибки'] as $reportKey => $reportTitle): ?>
                    <?php if ($valueReport[$reportKey]): ?>
                        <h3><?= $h($reportTitle) ?></h3>
                        <ul<?= $reportKey === 'errors' ? ' style="color:#a33"' : '' ?>><?php foreach ($valueReport[$reportKey] as $line): ?><li><?= $h($line) ?></li><?php endforeach; ?></ul>
                    <?php endif; ?>
                <?php endforeach; ?>
            </details>
        <?php endif; ?>
    </div>
<?php endforeach; ?>
<?php endif; ?>

<?php if ($activeTab === 'products'): ?>
<div class="lpp-panel">
    <h2>Найти товары</h2>
    <form method="get" action="<?= $h($APPLICATION->GetCurPage()) ?>">
        <input type="hidden" name="entity" value="properties">
        <input type="hidden" name="lang" value="<?= $h(LANGUAGE_ID) ?>">
        <input type="hidden" name="tab" value="products">
        <div class="lpp-toolbar">
            <label for="lpp-search">ID, название, бренд или артикул</label>
            <input class="adm-input" id="lpp-search" type="search" name="search" value="<?= $h($criteria['search']) ?>" size="45" maxlength="300">
            <select class="adm-input" name="classification_mode">
                <option value="pending" <?= $criteria['classification_mode'] === 'pending' ? 'selected' : '' ?>>Ещё не классифицированы</option>
                <option value="classified" <?= $criteria['classification_mode'] === 'classified' ? 'selected' : '' ?>>Уже в черновике</option>
                <option value="all" <?= $criteria['classification_mode'] === 'all' ? 'selected' : '' ?>>Все товары</option>
            </select>
            <select class="adm-input" name="branch">
                <option value="">Все ветки каталога</option>
                <?php foreach ($branches as $slug => $branch): ?>
                    <option value="<?= $h($slug) ?>" <?= $criteria['branch'] === $slug ? 'selected' : '' ?>><?= $h($branch['name']) ?></option>
                <?php endforeach; ?>
            </select>
            <input class="adm-btn" type="submit" value="Показать товары">
        </div>
    </form>
    <p class="lpp-muted">Активные товары с учётом выбранного состояния классификации. Всего в выборке: <?= (int)$totalProducts ?>. Обработанные товары скрываются из режима «Ещё не классифицированы».</p>
</div>

<div class="lpp-panel">
    <h2>Товары для классификации <span class="lpp-muted">(<?= count($products) ?> из <?= (int)$totalProducts ?>)</span></h2>
    <?php if ($pageCount > 1): ?>
        <div class="lpp-toolbar">
            <?php if ($criteria['page'] > 1): ?>
                <a class="adm-btn" href="<?= $h($buildPageUrl($criteria['page'] - 1)) ?>">Предыдущая страница</a>
            <?php endif; ?>
            <span>Страница <?= (int)$criteria['page'] ?> из <?= (int)$pageCount ?></span>
            <?php if ($criteria['page'] < $pageCount): ?>
                <a class="adm-btn" href="<?= $h($buildPageUrl($criteria['page'] + 1)) ?>">Следующая страница</a>
            <?php endif; ?>
        </div>
    <?php endif; ?>
    <?php if (!$products): ?>
        <p>По заданным условиям товары не найдены.</p>
    <?php else: ?>
        <form method="post" action="<?= $h($actionUrl) ?>#lpp-results" id="lpp-classify-form">
            <?= bitrix_sessid_post() ?>
            <input type="hidden" name="action" value="classify">
            <div class="lpp-toolbar">
                <input class="adm-btn adm-btn-green" type="submit" value="Классифицировать выбранные (до 200)">
                <button class="adm-btn" type="button" id="lpp-select-first">Выбрать первые 200</button>
                <button class="adm-btn" type="button" id="lpp-select-none">Снять выбор</button>
                <span class="lpp-muted">Повторный запуск заменяет только черновик выбранного товара.</span>
            </div>
            <table class="adm-list-table" style="width:100%">
                <thead>
                <tr class="adm-list-table-header">
                    <td style="width:35px"></td>
                    <td>Товар</td>
                    <td style="width:28%">Текущий раздел</td>
                    <td style="width:150px">Бренд</td>
                    <td style="width:150px">Артикул</td>
                    <td style="width:70px">ID</td>
                </tr>
                </thead>
                <tbody>
                <?php foreach ($products as $productId => $product): ?>
                    <tr>
                        <td><input class="lpp-product-checkbox" type="checkbox" name="product_ids[]" value="<?= (int)$productId ?>"></td>
                        <td><a href="<?= $h($product['URL']) ?>" target="_blank" rel="noopener"><?= $h($product['NAME']) ?></a></td>
                        <td><?= $h($sectionPaths[$productId]) ?></td>
                        <td><?= $h($product['BRAND']) ?></td>
                        <td><?= $h($product['ARTICLE']) ?></td>
                        <td><?= (int)$productId ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </form>
    <?php endif; ?>
</div>
<?php endif; ?>

<script>
(function () {
    var checkboxes = Array.prototype.slice.call(document.querySelectorAll('.lpp-product-checkbox'));
    var first = document.getElementById('lpp-select-first');
    var none = document.getElementById('lpp-select-none');
    if (first) {
        first.addEventListener('click', function () {
            checkboxes.forEach(function (checkbox, index) { checkbox.checked = index < 200; });
        });
    }
    if (none) {
        none.addEventListener('click', function () {
            checkboxes.forEach(function (checkbox) { checkbox.checked = false; });
        });
    }

    var aiCheckboxes = Array.prototype.slice.call(document.querySelectorAll('.lpp-ai-checkbox'));
    var selectAi = document.getElementById('lpp-select-ai');
    var unselectAi = document.getElementById('lpp-unselect-ai');
    if (selectAi) {
        selectAi.addEventListener('click', function () {
            aiCheckboxes.forEach(function (checkbox, index) { checkbox.checked = index < 200; });
        });
    }
    if (unselectAi) {
        unselectAi.addEventListener('click', function () {
            aiCheckboxes.forEach(function (checkbox) { checkbox.checked = false; });
        });
    }
    document.querySelectorAll('.lpp-category-input').forEach(function (input) {
        input.addEventListener('keydown', function (event) {
            if (event.key !== 'Enter') {
                return;
            }
            event.preventDefault();
            var saveButton = input.closest('tr').querySelector('button[value^="update_category:"]');
            if (saveButton) {
                saveButton.click();
            }
        });
    });

    var draftForm = document.getElementById('lpp-draft-form');
    var aiSubmit = document.getElementById('lpp-ai-submit');
    var aiQueueRunning = false;
    if (draftForm && aiSubmit && window.fetch && window.URLSearchParams) {
        aiSubmit.addEventListener('click', function (event) {
            event.preventDefault();
            if (aiQueueRunning) {
                return;
            }
            var selected = aiCheckboxes.filter(function (checkbox) { return checkbox.checked; })
                .map(function (checkbox) { return checkbox.value; });
            var queue = document.getElementById('lpp-ai-queue');
            var title = document.getElementById('lpp-ai-queue-title');
            var status = document.getElementById('lpp-ai-queue-status');
            var progress = document.getElementById('lpp-ai-queue-progress');
            queue.style.display = 'block';
            if (selected.length === 0 || selected.length > 200) {
                title.textContent = selected.length === 0
                    ? 'Выберите нераспознанные товары.'
                    : 'За один запуск можно выбрать не более 200 товаров.';
                status.textContent = '';
                return;
            }
            if (!window.confirm('Отправить выбранные товары во внешний API ИИ?')) {
                title.textContent = 'Запуск отменён';
                status.textContent = '';
                return;
            }

            var sessid = draftForm.querySelector('input[name="sessid"]').value;
            var delay = Math.max(0, parseInt(draftForm.dataset.requestDelay || '1000', 10));
            var completed = 0;
            aiQueueRunning = true;
            progress.max = selected.length;
            progress.value = 0;
            draftForm.querySelectorAll('button, input').forEach(function (control) { control.disabled = true; });
            selectAi.disabled = true;
            unselectAi.disabled = true;

            var showReloadButton = function () {
                if (status.querySelector('.lpp-reload-results')) {
                    return;
                }
                var reload = document.createElement('button');
                reload.type = 'button';
                reload.className = 'adm-btn lpp-reload-results';
                reload.style.marginLeft = '10px';
                reload.textContent = 'Обновить черновик';
                reload.addEventListener('click', function () { window.location.reload(); });
                status.appendChild(reload);
            };
            var stopQueue = function (message) {
                aiQueueRunning = false;
                title.textContent = 'Очередь остановлена';
                status.textContent = message + ' Уже обработанные товары сохранены. ';
                draftForm.querySelectorAll('button, input').forEach(function (control) { control.disabled = false; });
                selectAi.disabled = false;
                unselectAi.disabled = false;
                showReloadButton();
            };
            var updateRow = function (productId, classification) {
                var row = draftForm.querySelector('tr[data-product-row="' + productId + '"]');
                if (!row || !classification) {
                    return;
                }
                var checkbox = row.querySelector('.lpp-ai-checkbox');
                if (checkbox) {
                    checkbox.closest('td').textContent = '';
                }
                var input = row.querySelector('.lpp-category-input');
                input.value = classification.category_name || '';
                row.querySelector('[data-role="matched-by"]').textContent = classification.matched_by || 'ИИ';
                var confidence = row.querySelector('[data-role="confidence"]');
                confidence.textContent = classification.confidence_label || 'ИИ';
                confidence.className = 'lpp-confidence--' + (classification.confidence || 'review');
            };
            var runNext = function (index) {
                if (index >= selected.length) {
                    title.textContent = 'Очередь завершена';
                    status.textContent = 'Обработано товаров: ' + completed + '. Обновляем черновик…';
                    progress.value = completed;
                    window.setTimeout(function () { window.location.reload(); }, 1000);
                    return;
                }
                var productId = selected[index];
                title.textContent = 'Обработано ' + completed + ' из ' + selected.length;
                status.textContent = 'Товар #' + productId + ': ожидаем ответ ИИ. Не закрывайте страницу.';
                var body = new URLSearchParams();
                body.append('action', 'classify_ai');
                body.append('product_id', productId);
                body.append('sessid', sessid);
                fetch(draftForm.dataset.queueUrl, {
                    method: 'POST',
                    credentials: 'same-origin',
                    headers: {
                        'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8',
                        'X-Requested-With': 'XMLHttpRequest'
                    },
                    body: body.toString()
                }).then(function (response) {
                    return response.text().then(function (text) {
                        var data;
                        try {
                            data = JSON.parse(text.replace(/^\uFEFF/, '').trim());
                        } catch (e) {
                            var details = text.replace(/<[^>]*>/g, ' ').replace(/\s+/g, ' ').trim().slice(0, 300);
                            throw new Error('HTTP ' + response.status + '. Некорректный ответ' + (details ? ': ' + details : '.'));
                        }
                        if (!response.ok || !data.success) {
                            var message = data.errors && data.errors.length ? data.errors.join(' ') : 'Товар не обработан.';
                            throw new Error('HTTP ' + response.status + ': ' + message);
                        }
                        return data;
                    });
                }).then(function (data) {
                    completed++;
                    progress.value = completed;
                    if (data.classification) {
                        updateRow(productId, data.classification);
                    }
                    if (data.errors && data.errors.length) {
                        status.textContent = data.errors.join(' ');
                    }
                    if (data.fatal) {
                        stopQueue((data.errors || []).join(' '));
                        return;
                    }
                    window.setTimeout(function () { runNext(index + 1); }, delay);
                }).catch(function (error) {
                    stopQueue(error.message || 'Ошибка соединения.');
                });
            };
            runNext(0);
        });
    }

    document.querySelectorAll('.lpp-add-property').forEach(function (button) {
        button.addEventListener('click', function () {
            var form = button.closest('form');
            var template = document.getElementById('lpp-property-row-template');
            var index = parseInt(form.dataset.nextIndex || '0', 10);
            form.querySelector('.lpp-schema-properties').insertAdjacentHTML(
                'beforeend',
                template.innerHTML.replace(/__INDEX__/g, String(index))
            );
            form.dataset.nextIndex = String(index + 1);
        });
    });

    var schemaForm = document.getElementById('lpp-schema-generator');
    var schemaSubmit = document.getElementById('lpp-schema-submit');
    var schemaQueueRunning = false;
    if (schemaForm && schemaSubmit && window.fetch && window.URLSearchParams) {
        var schemaCheckboxes = Array.prototype.slice.call(schemaForm.querySelectorAll('.lpp-schema-category'));
        var schemaSelectFirst = document.getElementById('lpp-schema-select-first');
        var schemaSelectNone = document.getElementById('lpp-schema-select-none');
        schemaSelectFirst.addEventListener('click', function () {
            schemaCheckboxes.forEach(function (checkbox, index) { checkbox.checked = index < 50; });
        });
        schemaSelectNone.addEventListener('click', function () {
            schemaCheckboxes.forEach(function (checkbox) { checkbox.checked = false; });
        });
        schemaSubmit.addEventListener('click', function (event) {
            event.preventDefault();
            if (schemaQueueRunning) {
                return;
            }
            var selected = schemaCheckboxes.filter(function (checkbox) { return checkbox.checked; })
                .map(function (checkbox) { return checkbox.value; });
            var queue = document.getElementById('lpp-schema-queue');
            var title = document.getElementById('lpp-schema-queue-title');
            var status = document.getElementById('lpp-schema-queue-status');
            var progress = document.getElementById('lpp-schema-queue-progress');
            queue.style.display = 'block';
            if (selected.length === 0 || selected.length > 50) {
                title.textContent = selected.length === 0
                    ? 'Выберите хотя бы одну категорию.'
                    : 'За один запуск можно выбрать не более 50 категорий.';
                status.textContent = '';
                return;
            }
            if (!window.confirm('Сформировать шаблоны через ИИ? Существующие шаблоны выбранных категорий будут заменены.')) {
                queue.style.display = 'none';
                return;
            }

            var sessid = schemaForm.querySelector('input[name="sessid"]').value;
            var delay = Math.max(0, parseInt(schemaForm.dataset.requestDelay || '1000', 10));
            var completed = 0;
            schemaQueueRunning = true;
            progress.max = selected.length;
            progress.value = 0;
            schemaForm.querySelectorAll('button, input').forEach(function (control) { control.disabled = true; });

            var showReload = function () {
                var reload = document.createElement('button');
                reload.type = 'button';
                reload.className = 'adm-btn';
                reload.style.marginLeft = '10px';
                reload.textContent = 'Обновить шаблоны';
                reload.addEventListener('click', function () { window.location.reload(); });
                status.appendChild(reload);
            };
            var stopQueue = function (message) {
                schemaQueueRunning = false;
                title.textContent = 'Генерация остановлена';
                status.textContent = message + ' Уже созданные шаблоны сохранены. ';
                schemaForm.querySelectorAll('button, input').forEach(function (control) { control.disabled = false; });
                showReload();
            };
            var runNextSchema = function (index) {
                if (index >= selected.length) {
                    title.textContent = 'Генерация завершена';
                    status.textContent = 'Обработано категорий: ' + completed + '. Обновляем шаблоны…';
                    progress.value = completed;
                    window.setTimeout(function () { window.location.reload(); }, 1000);
                    return;
                }
                var categoryId = selected[index];
                title.textContent = 'Обработано ' + completed + ' из ' + selected.length;
                status.textContent = 'Категория ' + categoryId + ': ожидаем предложения свойств от ИИ.';
                var body = new URLSearchParams();
                body.append('action', 'generate_schema');
                body.append('category_id', categoryId);
                body.append('sessid', sessid);
                fetch(schemaForm.dataset.queueUrl, {
                    method: 'POST',
                    credentials: 'same-origin',
                    headers: {
                        'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8',
                        'X-Requested-With': 'XMLHttpRequest'
                    },
                    body: body.toString()
                }).then(function (response) {
                    return response.text().then(function (text) {
                        var data;
                        try {
                            data = JSON.parse(text.replace(/^\uFEFF/, '').trim());
                        } catch (e) {
                            var details = text.replace(/<[^>]*>/g, ' ').replace(/\s+/g, ' ').trim().slice(0, 300);
                            throw new Error('HTTP ' + response.status + '. Некорректный ответ' + (details ? ': ' + details : '.'));
                        }
                        if (!response.ok || !data.success) {
                            var message = data.errors && data.errors.length ? data.errors.join(' ') : 'Категория не обработана.';
                            throw new Error('HTTP ' + response.status + ': ' + message);
                        }
                        return data;
                    });
                }).then(function (data) {
                    completed++;
                    progress.value = completed;
                    if (data.property_count) {
                        var badge = schemaForm.querySelector('[data-schema-status-id="' + categoryId + '"]');
                        if (badge) {
                            badge.textContent = '· создано свойств: ' + data.property_count;
                        }
                    }
                    if (data.fatal) {
                        stopQueue((data.errors || []).join(' '));
                        return;
                    }
                    window.setTimeout(function () { runNextSchema(index + 1); }, delay);
                }).catch(function (error) {
                    stopQueue(error.message || 'Ошибка соединения.');
                });
            };
            runNextSchema(0);
        });
    }

    var valueForm = document.getElementById('lpp-value-generator');
    var valueSubmit = document.getElementById('lpp-value-submit');
    var valueQueueRunning = false;
    if (valueForm && valueSubmit && window.fetch && window.URLSearchParams) {
        var valueCheckboxes = Array.prototype.slice.call(valueForm.querySelectorAll('.lpp-value-product'));
        var valueSelectFirst = document.getElementById('lpp-value-select-first');
        var valueSelectErrors = document.getElementById('lpp-value-select-errors');
        var valueSelectPending = document.getElementById('lpp-value-select-pending');
        var valueSelectNone = document.getElementById('lpp-value-select-none');
        var categoryId = valueForm.querySelector('input[name="category_id"]').value;
        var errorStorageKey = 'lider-value-errors-' + categoryId;
        var storedErrors = [];
        try {
            storedErrors = JSON.parse(window.localStorage.getItem(errorStorageKey) || '[]');
            if (!Array.isArray(storedErrors)) {
                storedErrors = [];
            }
        } catch (e) {
            storedErrors = [];
        }
        var persistError = function (productId, hasError) {
            var row = valueForm.querySelector('[data-value-product-row="' + productId + '"]');
            if (row) {
                row.dataset.hasError = hasError ? '1' : '0';
                if (hasError) {
                    row.querySelector('[data-value-draft-status]').textContent = 'Ошибка API — повторить';
                }
            }
            storedErrors = storedErrors.filter(function (id) { return String(id) !== String(productId); });
            if (hasError) {
                storedErrors.push(String(productId));
            }
            try {
                window.localStorage.setItem(errorStorageKey, JSON.stringify(storedErrors));
            } catch (e) {
            }
        };
        valueCheckboxes.forEach(function (checkbox) {
            if (storedErrors.map(String).includes(String(checkbox.value))) {
                persistError(checkbox.value, true);
            }
        });
        valueSelectFirst.addEventListener('click', function () {
            valueCheckboxes.forEach(function (checkbox, index) { checkbox.checked = index < 50; });
        });
        valueSelectErrors.addEventListener('click', function () {
            valueCheckboxes.forEach(function (checkbox) {
                checkbox.checked = checkbox.closest('tr').dataset.hasError === '1';
            });
        });
        valueSelectPending.addEventListener('click', function () {
            valueCheckboxes.forEach(function (checkbox) {
                var row = checkbox.closest('tr');
                var status = row.querySelector('[data-value-draft-status]').textContent.trim();
                checkbox.checked = row.dataset.hasError === '1'
                    || (status.indexOf('Предложено:') !== 0 && status !== 'Черновик готов');
            });
        });
        valueSelectNone.addEventListener('click', function () {
            valueCheckboxes.forEach(function (checkbox) { checkbox.checked = false; });
        });
        valueSubmit.addEventListener('click', function (event) {
            event.preventDefault();
            if (valueQueueRunning) {
                return;
            }
            var selected = valueCheckboxes.filter(function (checkbox) { return checkbox.checked; })
                .map(function (checkbox) { return checkbox.value; });
            var queue = document.getElementById('lpp-value-queue');
            var title = document.getElementById('lpp-value-queue-title');
            var status = document.getElementById('lpp-value-queue-status');
            var progress = document.getElementById('lpp-value-queue-progress');
            queue.style.display = 'block';
            if (selected.length === 0 || selected.length > 50) {
                title.textContent = selected.length === 0
                    ? 'Выберите хотя бы один товар.'
                    : 'За один запуск можно выбрать не более 50 товаров.';
                status.textContent = '';
                return;
            }
            if (!window.confirm('Сформировать значения для ' + selected.length + ' товаров? На каждый товар потребуется до 3 запросов Brave и 1 запрос Kimi. Существующие черновики будут заменены.')) {
                queue.style.display = 'none';
                return;
            }

            var sessid = valueForm.querySelector('input[name="sessid"]').value;
            var delay = Math.max(0, parseInt(valueForm.dataset.requestDelay || '1000', 10));
            var completed = 0;
            valueQueueRunning = true;
            progress.max = selected.length;
            progress.value = 0;
            valueForm.querySelectorAll('button, input, select').forEach(function (control) { control.disabled = true; });

            var showReload = function () {
                var reload = document.createElement('button');
                reload.type = 'button';
                reload.className = 'adm-btn';
                reload.style.marginLeft = '10px';
                reload.textContent = 'Обновить значения';
                reload.addEventListener('click', function () { window.location.reload(); });
                status.appendChild(reload);
            };
            var stopQueue = function (message) {
                valueQueueRunning = false;
                title.textContent = 'Генерация остановлена';
                status.textContent = message + ' Уже созданные черновики сохранены. ';
                valueForm.querySelectorAll('button, input, select').forEach(function (control) { control.disabled = false; });
                showReload();
            };
            var queueErrors = [];
            var runNextValue = function (index, attempt) {
                attempt = attempt || 1;
                if (index >= selected.length) {
                    progress.value = completed;
                    if (queueErrors.length > 0) {
                        valueQueueRunning = false;
                        title.textContent = 'Генерация завершена с ошибками';
                        status.textContent = 'Обработано: ' + completed + '; ошибок: ' + queueErrors.length + '. '
                            + queueErrors.slice(-3).join(' ') + ' Уже созданные черновики сохранены. ';
                        valueForm.querySelectorAll('button, input, select').forEach(function (control) { control.disabled = false; });
                        showReload();
                    } else {
                        title.textContent = 'Генерация завершена';
                        status.textContent = 'Обработано товаров: ' + completed + '. Обновляем черновики…';
                        window.setTimeout(function () { window.location.reload(); }, 1000);
                    }
                    return;
                }
                var productId = selected[index];
                title.textContent = 'Обработано ' + completed + ' из ' + selected.length;
                status.textContent = 'Товар #' + productId + ': извлекаем значения свойств. Попытка ' + attempt + ' из 3.';
                var body = new URLSearchParams();
                body.append('action', 'generate_values');
                body.append('category_id', categoryId);
                body.append('product_id', productId);
                body.append('sessid', sessid);
                fetch(valueForm.dataset.queueUrl, {
                    method: 'POST',
                    credentials: 'same-origin',
                    headers: {
                        'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8',
                        'X-Requested-With': 'XMLHttpRequest'
                    },
                    body: body.toString()
                }).then(function (response) {
                    return response.text().then(function (text) {
                        var data;
                        try {
                            data = JSON.parse(text.replace(/^\uFEFF/, '').trim());
                        } catch (e) {
                            var details = text.replace(/<[^>]*>/g, ' ').replace(/\s+/g, ' ').trim().slice(0, 300);
                            throw new Error('HTTP ' + response.status + '. Некорректный ответ' + (details ? ': ' + details : '.'));
                        }
                        if (!response.ok || !data.success) {
                            var message = data.errors && data.errors.length ? data.errors.join(' ') : 'Товар не обработан.';
                            throw new Error('HTTP ' + response.status + ': ' + message);
                        }
                        return data;
                    });
                }).then(function (data) {
                    completed++;
                    progress.value = completed;
                    var row = valueForm.querySelector('[data-value-product-row="' + productId + '"]');
                    var hasApiError = data.errors && data.errors.length > 0;
                    if (row) {
                        row.querySelector('[data-value-draft-status]').textContent = hasApiError
                            ? 'Ошибка API — повторить'
                            : 'Предложено: ' + (data.proposed || 0);
                    }
                    persistError(productId, hasApiError);
                    if (data.errors && data.errors.length) {
                        queueErrors = queueErrors.concat(data.errors);
                    }
                    if (data.fatal) {
                        stopQueue((data.errors || []).join(' '));
                        return;
                    }
                    window.setTimeout(function () { runNextValue(index + 1, 1); }, delay);
                }).catch(function (error) {
                    if (attempt < 3) {
                        status.textContent = 'Товар #' + productId + ': ' + (error.message || 'Ошибка соединения')
                            + ' Повтор через 5 секунд…';
                        window.setTimeout(function () { runNextValue(index, attempt + 1); }, 5000);
                        return;
                    }
                    completed++;
                    progress.value = completed;
                    persistError(productId, true);
                    queueErrors.push('Товар #' + productId + ': ' + (error.message || 'Ошибка соединения.'));
                    status.textContent = 'Товар #' + productId + ' пропущен после 3 попыток. Продолжаем очередь.';
                    window.setTimeout(function () { runNextValue(index + 1, 1); }, delay);
                });
            };
            runNextValue(0, 1);
        });
    }

    var bulkApplyForm = document.getElementById('lpp-bulk-apply-form');
    if (bulkApplyForm) {
        var bulkCheckboxes = Array.prototype.slice.call(document.querySelectorAll('.lpp-bulk-product'));
        var bulkSelectAll = document.getElementById('lpp-bulk-select-all');
        var bulkSelectNone = document.getElementById('lpp-bulk-select-none');
        bulkSelectAll.addEventListener('click', function () {
            bulkCheckboxes.forEach(function (checkbox) {
                if (!checkbox.disabled) {
                    checkbox.checked = true;
                }
            });
        });
        bulkSelectNone.addEventListener('click', function () {
            bulkCheckboxes.forEach(function (checkbox) { checkbox.checked = false; });
        });
        bulkApplyForm.addEventListener('submit', function (event) {
            var selected = bulkCheckboxes.filter(function (checkbox) { return checkbox.checked; });
            if (selected.length === 0 || selected.length > 50) {
                event.preventDefault();
                window.alert(selected.length === 0
                    ? 'Выберите хотя бы один черновик.'
                    : 'За один запуск можно записать не более 50 черновиков.');
            }
        });
    }
})();
</script>

<?php
require_once $_SERVER['DOCUMENT_ROOT'] . '/bitrix/modules/main/include/epilog_admin.php';
