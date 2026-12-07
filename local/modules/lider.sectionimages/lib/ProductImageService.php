<?php

namespace Lider\SectionImages;

use CEventLog;
use CFile;
use CIBlockElement;
use RuntimeException;

class ProductImageService
{
    private BraveImageClient $client;
    private ProductCandidateSelector $selector;
    private ImageDownloader $downloader;
    private ProductRepository $products;

    public function __construct(
        BraveImageClient $client,
        ProductCandidateSelector $selector,
        ImageDownloader $downloader,
        ProductRepository $products
    ) {
        $this->client = $client;
        $this->selector = $selector;
        $this->downloader = $downloader;
        $this->products = $products;
    }

    public function findCandidates(array $product, string $customQuery = ''): array
    {
        $customQuery = trim($customQuery);
        if ($customQuery === '' && trim((string)($product['ARTICLE'] ?? '')) === '') {
            throw new RuntimeException('У товара не заполнен артикул. Укажите собственный поисковый запрос.');
        }
        $query = $customQuery !== ''
            ? mb_substr($customQuery, 0, 300)
            : $this->selector->buildQuery($product);
        $response = $this->client->search($query, 30);
        $candidates = $this->selector->select($response, $product, 5);
        $searchType = 'article';
        if (!$candidates && $this->selector->hasSearchableArticle($product)) {
            $nameQuery = $this->selector->buildNameQuery($product);
            if ($nameQuery !== $query) {
                usleep(1100000);
                $query = $nameQuery;
                $response = $this->client->search($query, 30);
            }
            $candidates = $this->selector->select($response, $product, 5, false);
            $searchType = 'name';
        }
        if (!$candidates) {
            throw new RuntimeException(
                'Не найдено подходящих изображений по артикулу и наименованию товара. Уточните поисковый запрос.'
            );
        }

        return [
            'product' => $product,
            'query' => $query,
            'search_type' => $searchType,
            'candidates' => $candidates,
        ];
    }

    public function assign(int $productId, array $candidate, string $imageMode = 'empty'): void
    {
        $imageMode = $imageMode === 'with_images' ? 'with_images' : 'empty';
        $product = $this->products->getProduct($productId, $imageMode);
        if (!$product) {
            throw new RuntimeException($imageMode === 'with_images'
                ? 'Товар не найден, неактивен или больше не содержит собственное изображение.'
                : 'Товар не найден, неактивен или уже содержит собственное изображение.');
        }
        $imageUrl = trim((string)($candidate['image_url'] ?? ''));
        if ($imageUrl === '') {
            throw new RuntimeException('Не выбрано изображение.');
        }

        $downloaded = $this->downloader->downloadPreferred(
            $imageUrl,
            trim((string)($candidate['original_url'] ?? ''))
        );
        $tmpPath = $downloaded['tmp_path'];
        try {
            $file = CFile::MakeFileArray($tmpPath);
            if (!is_array($file)) {
                throw new RuntimeException('Битрикс не смог подготовить файл изображения.');
            }
            $file['name'] = 'product-' . $productId . '.' . $downloaded['extension'];
            $file['type'] = $downloaded['mime'];
            $file['MODULE_ID'] = 'iblock';

            $iblockElement = new CIBlockElement();
            if (!$iblockElement->Update($productId, ['DETAIL_PICTURE' => $file])) {
                throw new RuntimeException('Ошибка сохранения товара: ' . $iblockElement->LAST_ERROR);
            }
        } finally {
            if (is_file($tmpPath)) {
                unlink($tmpPath);
            }
        }

        CEventLog::Add([
            'SEVERITY' => 'INFO',
            'AUDIT_TYPE_ID' => 'LIDER_PRODUCT_IMAGE_SET',
            'MODULE_ID' => 'lider.sectionimages',
            'ITEM_ID' => (string)$productId,
            'SITE_ID' => defined('SITE_ID') ? SITE_ID : '',
            'DESCRIPTION' => 'Установлено изображение товара «' . $product['NAME'] . '», '
                . $product['BRAND'] . ' ' . $product['ARTICLE'] . '. Источник: '
                . (string)($candidate['page_url'] ?: $imageUrl),
        ]);
    }
}
