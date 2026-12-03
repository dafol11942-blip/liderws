<?php

namespace Lider\SectionImages;

use CEventLog;
use CFile;
use CIBlockSection;
use RuntimeException;

class SectionImageService
{
    private BraveImageClient $client;
    private CandidateSelector $selector;
    private ImageDownloader $downloader;
    private SectionRepository $sections;

    public function __construct(
        BraveImageClient $client,
        CandidateSelector $selector,
        ImageDownloader $downloader,
        SectionRepository $sections
    ) {
        $this->client = $client;
        $this->selector = $selector;
        $this->downloader = $downloader;
        $this->sections = $sections;
    }

    public function findCandidates(array $section, string $customQuery = ''): array
    {
        $query = trim($customQuery) !== ''
            ? mb_substr(trim($customQuery), 0, 300)
            : $this->selector->buildQuery($section['NAME'], (string)($section['PATH'] ?? ''));
        $response = $this->client->search($query, 30);
        $allowBrands = mb_stripos((string)($section['PATH'] ?? ''), 'масл') !== false;
        $candidates = $this->selector->select($response, $section['NAME'], 5, $allowBrands);
        if (!$candidates) {
            throw new RuntimeException('Не найдено подходящих изображений.');
        }

        return [
            'section' => $section,
            'query' => $query,
            'candidates' => $candidates,
        ];
    }

    public function assign(int $sectionId, array $candidate): void
    {
        $section = $this->sections->getEmptySection($sectionId);
        if (!$section) {
            throw new RuntimeException('Раздел не найден, неактивен или уже содержит изображение.');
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
            $file['name'] = 'section-' . $sectionId . '.' . $downloaded['extension'];
            $file['type'] = $downloaded['mime'];
            $file['MODULE_ID'] = 'iblock';

            $iblockSection = new CIBlockSection();
            if (!$iblockSection->Update($sectionId, ['PICTURE' => $file], false, false)) {
                throw new RuntimeException('Ошибка сохранения раздела: ' . $iblockSection->LAST_ERROR);
            }
        } finally {
            if (is_file($tmpPath)) {
                unlink($tmpPath);
            }
        }

        CEventLog::Add([
            'SEVERITY' => 'INFO',
            'AUDIT_TYPE_ID' => 'LIDER_SECTION_IMAGE_SET',
            'MODULE_ID' => 'lider.sectionimages',
            'ITEM_ID' => (string)$sectionId,
            'SITE_ID' => defined('SITE_ID') ? SITE_ID : '',
            'DESCRIPTION' => 'Установлено универсальное изображение раздела «' . $section['NAME'] . '». Источник: '
                . (string)($candidate['page_url'] ?: $imageUrl),
        ]);
    }
}
