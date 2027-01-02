<?php

declare(strict_types=1);

namespace RootBa\SparkInt\Controller\Backend;

use Psr\Http\Message\ResponseInterface;
use TYPO3\CMS\Backend\Routing\UriBuilder as BackendUriBuilder;
use TYPO3\CMS\Backend\Template\Components\ButtonBar;
use TYPO3\CMS\Backend\Template\ModuleTemplate;
use TYPO3\CMS\Backend\Template\ModuleTemplateFactory;
use TYPO3\CMS\Core\Authentication\BackendUserAuthentication;
use TYPO3\CMS\Core\Database\Connection;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Database\Query\QueryBuilder;
use TYPO3\CMS\Core\Database\Query\Restriction\DeletedRestriction;
use TYPO3\CMS\Core\DataHandling\DataHandler;
use TYPO3\CMS\Core\Http\RedirectResponse;
use TYPO3\CMS\Core\Imaging\Icon;
use TYPO3\CMS\Core\Imaging\IconFactory;
use TYPO3\CMS\Core\Site\SiteFinder;
use TYPO3\CMS\Core\Type\ContextualFeedbackSeverity;
use TYPO3\CMS\Core\Utility\GeneralUtility;
use TYPO3\CMS\Extbase\Mvc\Controller\ActionController;

/**
 * Backend module controller for News & Events management.
 * Replaces the paid EXT:news_administration stub with an editor-accessible
 * manager featuring DB-backed editable full templates grouped by category,
 * search, multi-filter, health chips, duplicate-as-draft and quick toggles.
 *
 * @author Ernedin Zajko <ezajko@root.ba>
 */
class NewsAdminController extends ActionController
{
    private const TABLE_NEWS = 'tx_news_domain_model_news';
    private const TABLE_CATEGORY = 'sys_category';
    private const TABLE_CATEGORY_MM = 'sys_category_record_mm';
    private const TABLE_FILE_REF = 'sys_file_reference';
    private const TABLE_FILE = 'sys_file';
    private const TABLE_PAGES = 'pages';

    private const ITEMS_PER_PAGE = 25;
    private const DEFAULT_STORAGE_PID = 992;
    private const NEWS_DETAIL_PID = 1025;
    private const EVENT_DETAIL_PID = 1602;

    /**
     * Category badge accents matching www-sds _spark-extensions.scss.
     *
     * @var array<int, array{bg: string, ink: string}>
     */
    private const CATEGORY_COLORS = [
        2  => ['bg' => '#f5e7ec', 'ink' => '#861F41'],
        4  => ['bg' => '#eef0f1', 'ink' => '#5F6265'],
        13 => ['bg' => '#fff9db', 'ink' => '#6B5600'],
        14 => ['bg' => '#e6f0f6', 'ink' => '#00629B'],
        27 => ['bg' => '#e6eaf0', 'ink' => '#002855'],
        32 => ['bg' => '#fcefe3', 'ink' => '#B45309'],
        34 => ['bg' => '#f2e5f3', 'ink' => '#772583'],
        35 => ['bg' => '#e0f1f2', 'ink' => '#007377'],
        36 => ['bg' => '#e0f5fb', 'ink' => '#006E85'],
        37 => ['bg' => '#f9e5ea', 'ink' => '#BA0C2F'],
        38 => ['bg' => '#f3e6f3', 'ink' => '#981D97'],
        39 => ['bg' => '#e0f2f4', 'ink' => '#007377'],
        59 => ['bg' => '#fcefe3', 'ink' => '#B45309'],
        60 => ['bg' => '#e3f0ea', 'ink' => '#006341'],
    ];

    public function __construct(
        protected readonly ModuleTemplateFactory $moduleTemplateFactory,
        protected readonly BackendUriBuilder $backendUriBuilder,
        protected readonly IconFactory $iconFactory,
        protected readonly SiteFinder $siteFinder,
        protected readonly ConnectionPool $connectionPool,
    ) {}

    public function indexAction(): ResponseInterface
    {
        $moduleTemplate = $this->moduleTemplateFactory->create($this->request);

        $queryParams = $this->request->getQueryParams();
        $postParams = (array)($this->request->getParsedBody() ?? []);

        $rawFilter = $postParams['filter'] ?? $queryParams['filter'] ?? [];
        if (!is_array($rawFilter)) {
            $rawFilter = [];
        }
        $filter = [
            'search' => trim((string)($rawFilter['search'] ?? '')),
            'category' => (string)($rawFilter['category'] ?? ''),
            'type' => (string)($rawFilter['type'] ?? ''),
            'status' => (string)($rawFilter['status'] ?? ''),
            'storagePid' => (string)($rawFilter['storagePid'] ?? ''),
            'dateFrom' => trim((string)($rawFilter['dateFrom'] ?? '')),
            'dateTo' => trim((string)($rawFilter['dateTo'] ?? '')),
            'quick' => (string)($rawFilter['quick'] ?? ''),
        ];

        $allowedSorts = ['datetime', 'title', 'tstamp', 'uid'];
        $sort = (string)($queryParams['sort'] ?? $postParams['sort'] ?? 'datetime');
        if (!in_array($sort, $allowedSorts, true)) {
            $sort = 'datetime';
        }
        $direction = strtoupper((string)($queryParams['direction'] ?? $postParams['direction'] ?? 'DESC')) === 'ASC' ? 'ASC' : 'DESC';

        $currentPage = max(1, (int)($queryParams['page'] ?? $postParams['page'] ?? 1));
        $templatesPid = $this->getTemplatesPid();
        $defaultStoragePid = $this->getDefaultStoragePid();
        $storagePids = $this->getStoragePids($templatesPid);

        $stats = $this->fetchStats($templatesPid, $storagePids);
        $storageFolders = $this->fetchStorageFolders($templatesPid, $storagePids);
        $categories = $this->fetchCategories();

        $countQb = $this->createFilteredQuery($filter, true, $templatesPid, $storagePids);
        $totalItems = (int)$countQb->executeQuery()->fetchOne();
        $totalPages = max(1, (int)ceil($totalItems / self::ITEMS_PER_PAGE));
        if ($currentPage > $totalPages) {
            $currentPage = $totalPages;
        }
        $offset = ($currentPage - 1) * self::ITEMS_PER_PAGE;

        $listQb = $this->createFilteredQuery($filter, false, $templatesPid, $storagePids);
        $listQb
            ->orderBy('n.' . $sort, $direction)
            ->addOrderBy('n.uid', 'DESC')
            ->setFirstResult($offset)
            ->setMaxResults(self::ITEMS_PER_PAGE);
        $rows = $listQb->executeQuery()->fetchAllAssociative();

        $uids = array_map(static fn(array $r): int => (int)$r['uid'], $rows);
        $catMap = $this->fetchCategoriesForNews($uids);
        $fileMap = $this->fetchFilesForNews($uids);
        $folderMap = [];
        foreach ($storageFolders as $f) {
            $folderMap[(int)$f['uid']] = (string)$f['title'];
        }

        $filterArgs = array_filter($filter, static fn(string $v): bool => $v !== '');
        $returnUrl = (string)$this->backendUriBuilder->buildUriFromRoute('web_spark_news', [
            'filter' => $filterArgs,
            'sort' => $sort,
            'direction' => strtolower($direction),
            'page' => $currentPage,
        ]);

        $items = [];
        foreach ($rows as $row) {
            $uid = (int)$row['uid'];
            $isEvent = (int)($row['is_event'] ?? 0) === 1;
            $hidden = (int)($row['hidden'] ?? 0) === 1;
            $isTop = (int)($row['istopnews'] ?? 0) === 1;
            $pid = (int)$row['pid'];
            $files = $fileMap[$uid] ?? [];
            $fileNames = array_map(static fn(array $f): string => (string)$f['name'], $files);

            $items[] = [
                'uid' => $uid,
                'pid' => $pid,
                'folderTitle' => $folderMap[$pid] ?? ('PID ' . $pid),
                'title' => (string)$row['title'],
                'datetime' => (int)$row['datetime'],
                'tstamp' => (int)$row['tstamp'],
                'hidden' => $hidden,
                'isEvent' => $isEvent,
                'isTopNews' => $isTop,
                'mediaCount' => (int)($row['fal_media'] ?? 0),
                'fileCount' => count($files),
                'fileTooltip' => implode("\n", $fileNames),
                'categories' => $catMap[$uid] ?? [],
                'editUrl' => (string)$this->backendUriBuilder->buildUriFromRoute('record_edit', [
                    'edit' => [self::TABLE_NEWS => [$uid => 'edit']],
                    'returnUrl' => $returnUrl,
                ]),
                'deleteUrl' => (string)$this->backendUriBuilder->buildUriFromRoute('tce_db', [
                    'cmd' => [self::TABLE_NEWS => [$uid => ['delete' => 1]]],
                    'redirect' => $returnUrl,
                ]),
                'previewUrl' => $this->buildFrontendPreviewUrl($uid, $isEvent),
                'toggleHiddenUrl' => $this->uriBuilder->reset()->uriFor('toggleHidden', [
                    'uid' => $uid,
                    'returnUrl' => $returnUrl,
                ]),
                'toggleTopUrl' => $this->uriBuilder->reset()->uriFor('toggleTopNews', [
                    'uid' => $uid,
                    'returnUrl' => $returnUrl,
                ]),
                'duplicateUrl' => $this->uriBuilder->reset()->uriFor('duplicate', [
                    'uid' => $uid,
                    'returnUrl' => $returnUrl,
                ]),
            ];
        }

        $targetPid = ((int)$filter['storagePid'] > 0) ? (int)$filter['storagePid'] : $defaultStoragePid;
        $templateGroups = $this->fetchTemplatesGrouped($templatesPid, $targetPid, $returnUrl);
        $templateCount = 0;
        foreach ($templateGroups as $g) {
            $templateCount += count($g['items']);
        }

        $pagination = $this->buildPagination($currentPage, $totalPages);
        $hasActiveFilter = (bool)$filterArgs;

        $this->addDocHeaderButtons($moduleTemplate, $targetPid, $returnUrl, 'index');

        $moduleTemplate->assignMultiple([
            'items' => $items,
            'filter' => $filter,
            'hasActiveFilter' => $hasActiveFilter,
            'sort' => $sort,
            'direction' => strtolower($direction),
            'nextDirection' => $direction === 'ASC' ? 'desc' : 'asc',
            'currentPage' => $currentPage,
            'totalPages' => $totalPages,
            'totalItems' => $totalItems,
            'rangeStart' => $totalItems > 0 ? $offset + 1 : 0,
            'rangeEnd' => min($totalItems, $offset + count($items)),
            'pagination' => $pagination,
            'categories' => $categories,
            'storageFolders' => $storageFolders,
            'templateGroups' => $templateGroups,
            'templateCount' => $templateCount,
            'templatesPid' => $templatesPid,
            'stats' => $stats,
            'returnUrl' => $returnUrl,
            'filterArgs' => $filterArgs,
        ]);

        return $moduleTemplate->renderResponse('Backend/NewsAdmin/Index');
    }

    public function templatesAction(): ResponseInterface
    {
        $moduleTemplate = $this->moduleTemplateFactory->create($this->request);
        $templatesPid = $this->getTemplatesPid();
        $returnUrl = (string)$this->uriBuilder->reset()->uriFor('templates');
        $indexReturnUrl = (string)$this->backendUriBuilder->buildUriFromRoute('web_spark_news');

        $templateGroups = $this->fetchTemplatesGrouped($templatesPid, $this->getDefaultStoragePid(), $returnUrl, $indexReturnUrl);
        $totalTemplates = 0;
        foreach ($templateGroups as $g) {
            $totalTemplates += count($g['items']);
        }

        $newTemplateUrl = $templatesPid > 0
            ? (string)$this->backendUriBuilder->buildUriFromRoute('record_edit', [
                'edit' => [self::TABLE_NEWS => [$templatesPid => 'new']],
                'defVals' => [self::TABLE_NEWS => ['hidden' => 1, 'datetime' => time()]],
                'returnUrl' => $returnUrl,
            ])
            : '';

        $categories = $this->fetchCategories();
        $categoryNewLinks = [];
        if ($templatesPid > 0) {
            foreach ($categories as $cat) {
                if ($cat['parent'] > 0) {
                    continue;
                }
                $colors = self::CATEGORY_COLORS[$cat['uid']] ?? ['bg' => '#eef0f1', 'ink' => '#495057'];
                $categoryNewLinks[] = [
                    'uid' => $cat['uid'],
                    'title' => $cat['title'],
                    'ink' => $colors['ink'],
                    'url' => (string)$this->backendUriBuilder->buildUriFromRoute('record_edit', [
                        'edit' => [self::TABLE_NEWS => [$templatesPid => 'new']],
                        'defVals' => [self::TABLE_NEWS => [
                            'hidden' => 1,
                            'categories' => (string)$cat['uid'],
                            'is_event' => $cat['uid'] === 32 ? 1 : 0,
                            'datetime' => time(),
                        ]],
                        'returnUrl' => $returnUrl,
                    ]),
                ];
            }
        }

        $this->addDocHeaderButtons($moduleTemplate, $templatesPid > 0 ? $templatesPid : $this->getDefaultStoragePid(), $returnUrl, 'templates');

        $moduleTemplate->assignMultiple([
            'templateGroups' => $templateGroups,
            'totalTemplates' => $totalTemplates,
            'templatesPid' => $templatesPid,
            'newTemplateUrl' => $newTemplateUrl,
            'categoryNewLinks' => $categoryNewLinks,
            'stats' => $this->fetchStats($templatesPid, $this->getStoragePids($templatesPid)),
        ]);

        return $moduleTemplate->renderResponse('Backend/NewsAdmin/Templates');
    }

    public function useTemplateAction(int $uid, int $targetPid = 0, string $returnUrl = ''): ResponseInterface
    {
        $templatesPid = $this->getTemplatesPid();
        $row = $this->fetchSingleNews($uid);
        if ($row === null || ($templatesPid > 0 && (int)$row['pid'] !== $templatesPid)) {
            $this->addFlashMessage('Šablon nije pronađen.', '', ContextualFeedbackSeverity::ERROR);
            return new RedirectResponse($this->safeReturnUrl($returnUrl));
        }

        $destPid = $targetPid > 0 ? $targetPid : $this->getDefaultStoragePid();
        $dataHandler = GeneralUtility::makeInstance(DataHandler::class);
        $dataHandler->start([], [
            self::TABLE_NEWS => [
                $uid => [
                    'copy' => [
                        'action' => 'paste',
                        'target' => $destPid,
                        'update' => [
                            'hidden' => 1,
                            'istopnews' => 0,
                            'datetime' => time(),
                            'path_segment' => '',
                            'title' => (string)$row['title'],
                        ],
                    ],
                ],
            ],
        ]);
        $dataHandler->process_cmdmap();

        $newUid = (int)($dataHandler->copyMappingArray_merged[self::TABLE_NEWS][$uid] ?? 0);
        if ($newUid > 0) {
            $editUrl = (string)$this->backendUriBuilder->buildUriFromRoute('record_edit', [
                'edit' => [self::TABLE_NEWS => [$newUid => 'edit']],
                'returnUrl' => $this->safeReturnUrl($returnUrl),
            ]);
            return new RedirectResponse($editUrl);
        }

        $this->addFlashMessage('Kreiranje objave iz šablona nije uspjelo.', '', ContextualFeedbackSeverity::ERROR);
        return new RedirectResponse($this->safeReturnUrl($returnUrl));
    }

    public function duplicateTemplateAction(int $uid, string $returnUrl = ''): ResponseInterface
    {
        $templatesPid = $this->getTemplatesPid();
        $row = $this->fetchSingleNews($uid);
        if ($row === null || $templatesPid <= 0 || (int)$row['pid'] !== $templatesPid) {
            $this->addFlashMessage('Šablon nije pronađen.', '', ContextualFeedbackSeverity::ERROR);
            return new RedirectResponse($this->safeReturnUrl($returnUrl));
        }

        $dataHandler = GeneralUtility::makeInstance(DataHandler::class);
        $dataHandler->start([], [
            self::TABLE_NEWS => [
                $uid => [
                    'copy' => [
                        'action' => 'paste',
                        'target' => $templatesPid,
                        'update' => [
                            'hidden' => 1,
                            'istopnews' => 0,
                            'datetime' => time(),
                            'title' => '[KOP] ' . (string)$row['title'],
                        ],
                    ],
                ],
            ],
        ]);
        $dataHandler->process_cmdmap();

        $newUid = (int)($dataHandler->copyMappingArray_merged[self::TABLE_NEWS][$uid] ?? 0);
        if ($newUid > 0) {
            $editUrl = (string)$this->backendUriBuilder->buildUriFromRoute('record_edit', [
                'edit' => [self::TABLE_NEWS => [$newUid => 'edit']],
                'returnUrl' => (string)$this->uriBuilder->reset()->uriFor('templates'),
            ]);
            return new RedirectResponse($editUrl);
        }

        $this->addFlashMessage('Kopiranje šablona nije uspjelo.', '', ContextualFeedbackSeverity::ERROR);
        return new RedirectResponse($this->safeReturnUrl($returnUrl));
    }

    public function toggleHiddenAction(int $uid, string $returnUrl = ''): ResponseInterface
    {
        $row = $this->fetchSingleNews($uid);
        if ($row !== null) {
            $newVal = (int)$row['hidden'] === 1 ? 0 : 1;
            $dataHandler = GeneralUtility::makeInstance(DataHandler::class);
            $dataHandler->start([self::TABLE_NEWS => [$uid => ['hidden' => $newVal]]], []);
            $dataHandler->process_datamap();
            $this->addFlashMessage(
                $newVal === 1 ? 'Zapis je sakriven.' : 'Zapis je objavljen.',
                '',
                ContextualFeedbackSeverity::OK
            );
        }
        return new RedirectResponse($this->safeReturnUrl($returnUrl));
    }

    public function toggleTopNewsAction(int $uid, string $returnUrl = ''): ResponseInterface
    {
        $row = $this->fetchSingleNews($uid);
        if ($row !== null) {
            $newVal = (int)$row['istopnews'] === 1 ? 0 : 1;
            $dataHandler = GeneralUtility::makeInstance(DataHandler::class);
            $dataHandler->start([self::TABLE_NEWS => [$uid => ['istopnews' => $newVal]]], []);
            $dataHandler->process_datamap();
            $this->addFlashMessage(
                $newVal === 1 ? 'Označeno kao istaknuto (Top news).' : 'Uklonjena oznaka istaknuto.',
                '',
                ContextualFeedbackSeverity::OK
            );
        }
        return new RedirectResponse($this->safeReturnUrl($returnUrl));
    }

    public function duplicateAction(int $uid, string $returnUrl = ''): ResponseInterface
    {
        $row = $this->fetchSingleNews($uid);
        if ($row === null) {
            $this->addFlashMessage('Zapis nije pronađen.', '', ContextualFeedbackSeverity::ERROR);
            return new RedirectResponse($this->safeReturnUrl($returnUrl));
        }

        $targetPid = (int)$row['pid'] > 0 ? (int)$row['pid'] : $this->getDefaultStoragePid();
        $dataHandler = GeneralUtility::makeInstance(DataHandler::class);
        $dataHandler->start([], [
            self::TABLE_NEWS => [
                $uid => [
                    'copy' => [
                        'action' => 'paste',
                        'target' => $targetPid,
                        'update' => [
                            'hidden' => 1,
                            'istopnews' => 0,
                            'datetime' => time(),
                            'path_segment' => '',
                            'title' => '[KOP] ' . (string)$row['title'],
                        ],
                    ],
                ],
            ],
        ]);
        $dataHandler->process_cmdmap();

        $newUid = (int)($dataHandler->copyMappingArray_merged[self::TABLE_NEWS][$uid] ?? 0);
        if ($newUid > 0) {
            $editUrl = (string)$this->backendUriBuilder->buildUriFromRoute('record_edit', [
                'edit' => [self::TABLE_NEWS => [$newUid => 'edit']],
                'returnUrl' => $this->safeReturnUrl($returnUrl),
            ]);
            return new RedirectResponse($editUrl);
        }

        $this->addFlashMessage('Kopiranje zapisa nije uspjelo.', '', ContextualFeedbackSeverity::ERROR);
        return new RedirectResponse($this->safeReturnUrl($returnUrl));
    }

    private function getSiteSetting(string $key, mixed $default = null): mixed
    {
        try {
            foreach ($this->siteFinder->getAllSites() as $site) {
                $val = $site->getSettings()->get($key, null);
                if ($val !== null && $val !== '') {
                    return $val;
                }
            }
        } catch (\Throwable) {
            // Fall through to default
        }
        return $default;
    }

    private function getDefaultStoragePid(): int
    {
        return (int)$this->getSiteSetting('sparkint.news.recordStoragePid', self::DEFAULT_STORAGE_PID);
    }

    /**
     * @return int[]
     */
    private function getStoragePids(int $templatesPid): array
    {
        $raw = (string)$this->getSiteSetting('sparkint.news.storagePids', '');
        if ($raw === '') {
            return [];
        }
        $pids = array_values(array_unique(array_filter(
            array_map('intval', explode(',', $raw)),
            static fn(int $pid): bool => $pid > 0 && $pid !== $templatesPid
        )));
        return $pids;
    }

    private function getTemplatesPid(): int
    {
        $pid = (int)$this->getSiteSetting('sparkint.news.templatesPid', 0);
        if ($pid > 0) {
            return $pid;
        }
        $legacy = (int)$this->getSiteSetting('spark_news_templates_pid', 0);
        if ($legacy > 0) {
            return $legacy;
        }

        $conn = $this->connectionPool->getConnectionForTable(self::TABLE_PAGES);
        $found = $conn->executeQuery(
            'SELECT uid FROM ' . self::TABLE_PAGES . ' WHERE doktype = 254 AND title = ? AND deleted = 0 ORDER BY uid ASC LIMIT 1',
            ['News Templates'],
            [Connection::PARAM_STR]
        )->fetchOne();

        return $found ? (int)$found : 0;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function fetchTemplatesGrouped(int $templatesPid, int $targetPid, string $editReturnUrl, string $useReturnUrl = ''): array
    {
        if ($templatesPid <= 0) {
            return [];
        }
        if ($useReturnUrl === '') {
            $useReturnUrl = $editReturnUrl;
        }

        $conn = $this->connectionPool->getConnectionForTable(self::TABLE_NEWS);
        $rows = $conn->executeQuery(
            'SELECT uid, title, bodytext, is_event, fal_related_files, sorting, tstamp
             FROM ' . self::TABLE_NEWS . '
             WHERE pid = ? AND deleted = 0 AND sys_language_uid = 0
             ORDER BY sorting ASC, title ASC',
            [$templatesPid],
            [Connection::PARAM_INT]
        )->fetchAllAssociative();

        if (empty($rows)) {
            return [];
        }

        $uids = array_map(static fn(array $r): int => (int)$r['uid'], $rows);
        $catMap = $this->fetchCategoriesForNews($uids);

        $groups = [];
        foreach ($rows as $row) {
            $uid = (int)$row['uid'];
            $cats = $catMap[$uid] ?? [];
            $primary = $cats[0] ?? ['uid' => 0, 'title' => 'Ostalo', 'bg' => '#eef0f1', 'ink' => '#495057'];
            $groupKey = (int)$primary['uid'];

            if (!isset($groups[$groupKey])) {
                $groups[$groupKey] = [
                    'uid' => $groupKey,
                    'title' => (string)$primary['title'],
                    'bg' => (string)$primary['bg'],
                    'ink' => (string)$primary['ink'],
                    'newInCatUrl' => (string)$this->backendUriBuilder->buildUriFromRoute('record_edit', [
                        'edit' => [self::TABLE_NEWS => [$templatesPid => 'new']],
                        'defVals' => [self::TABLE_NEWS => array_filter([
                            'hidden' => 1,
                            'categories' => $groupKey > 0 ? (string)$groupKey : '',
                            'is_event' => $groupKey === 32 ? 1 : 0,
                            'datetime' => time(),
                        ], static fn(mixed $v): bool => $v !== '')],
                        'returnUrl' => $editReturnUrl,
                    ]),
                    'items' => [],
                ];
            }

            $plain = html_entity_decode(strip_tags((string)$row['bodytext']), ENT_QUOTES | ENT_HTML5, 'UTF-8');
            $plain = trim(preg_replace('/\s+/u', ' ', $plain) ?? '');
            if (mb_strlen($plain) > 150) {
                $plain = mb_substr($plain, 0, 147) . '…';
            }

            $groups[$groupKey]['items'][] = [
                'uid' => $uid,
                'title' => (string)$row['title'],
                'preview' => $plain,
                'isEvent' => (int)$row['is_event'] === 1,
                'fileCount' => (int)$row['fal_related_files'],
                'categories' => $cats,
                'tstamp' => (int)$row['tstamp'],
                'useUrl' => $this->uriBuilder->reset()->uriFor('useTemplate', [
                    'uid' => $uid,
                    'targetPid' => $targetPid,
                    'returnUrl' => $useReturnUrl,
                ]),
                'editUrl' => (string)$this->backendUriBuilder->buildUriFromRoute('record_edit', [
                    'edit' => [self::TABLE_NEWS => [$uid => 'edit']],
                    'returnUrl' => $editReturnUrl,
                ]),
                'duplicateUrl' => $this->uriBuilder->reset()->uriFor('duplicateTemplate', [
                    'uid' => $uid,
                    'returnUrl' => $editReturnUrl,
                ]),
                'deleteUrl' => (string)$this->backendUriBuilder->buildUriFromRoute('tce_db', [
                    'cmd' => [self::TABLE_NEWS => [$uid => ['delete' => 1]]],
                    'redirect' => $editReturnUrl,
                ]),
            ];
        }

        // Sort groups by sys_category sorting order (with "Ostalo" last)
        $order = [4 => 1, 14 => 2, 2 => 3, 34 => 4, 27 => 5, 32 => 6, 13 => 7, 59 => 8, 60 => 9, 0 => 99];
        usort($groups, static fn(array $a, array $b): int => ($order[$a['uid']] ?? 50) <=> ($order[$b['uid']] ?? 50));

        return $groups;
    }

    /**
     * @param array<string, string> $filter
     * @param int[] $storagePids
     */
    private function createFilteredQuery(array $filter, bool $isCount, int $templatesPid, array $storagePids = []): QueryBuilder
    {
        $qb = $this->connectionPool->getQueryBuilderForTable(self::TABLE_NEWS);
        $qb->getRestrictions()->removeAll()->add(GeneralUtility::makeInstance(DeletedRestriction::class));

        if ($isCount) {
            $qb->count('n.uid')->from(self::TABLE_NEWS, 'n');
        } else {
            $qb->select(
                'n.uid',
                'n.pid',
                'n.title',
                'n.datetime',
                'n.tstamp',
                'n.hidden',
                'n.is_event',
                'n.istopnews',
                'n.fal_media',
                'n.fal_related_files'
            )->from(self::TABLE_NEWS, 'n');
        }

        $qb->where($qb->expr()->eq('n.sys_language_uid', 0));
        if (!empty($storagePids)) {
            $qb->andWhere(
                $qb->expr()->in('n.pid', $qb->createNamedParameter($storagePids, Connection::PARAM_INT_ARRAY))
            );
        } elseif ($templatesPid > 0) {
            $qb->andWhere(
                $qb->expr()->neq('n.pid', $qb->createNamedParameter($templatesPid, Connection::PARAM_INT))
            );
        }

        if ($filter['search'] !== '') {
            $term = $filter['search'];
            $like = '%' . $qb->escapeLikeWildcards($term) . '%';
            $ors = [
                $qb->expr()->like('n.title', $qb->createNamedParameter($like)),
                $qb->expr()->like('n.teaser', $qb->createNamedParameter($like)),
                $qb->expr()->like('n.bodytext', $qb->createNamedParameter($like)),
            ];
            if (ctype_digit($term)) {
                $ors[] = $qb->expr()->eq('n.uid', $qb->createNamedParameter((int)$term, Connection::PARAM_INT));
            }
            $qb->andWhere($qb->expr()->or(...$ors));
        }

        if ($filter['category'] !== '' && ctype_digit($filter['category'])) {
            $catUid = (int)$filter['category'];
            $subQb = $this->connectionPool->getQueryBuilderForTable(self::TABLE_CATEGORY_MM);
            $subQb->select('uid_foreign')
                ->from(self::TABLE_CATEGORY_MM)
                ->where(
                    $subQb->expr()->eq('tablenames', $subQb->createNamedParameter(self::TABLE_NEWS)),
                    $subQb->expr()->eq('fieldname', $subQb->createNamedParameter('categories')),
                    $subQb->expr()->eq('uid_local', $subQb->createNamedParameter($catUid, Connection::PARAM_INT))
                );
            $matchingIds = $subQb->executeQuery()->fetchFirstColumn();
            if (empty($matchingIds)) {
                $qb->andWhere($qb->expr()->eq('n.uid', 0));
            } else {
                $qb->andWhere(
                    $qb->expr()->in('n.uid', $qb->createNamedParameter(array_map('intval', $matchingIds), Connection::PARAM_INT_ARRAY))
                );
            }
        }

        if ($filter['type'] === 'news') {
            $qb->andWhere($qb->expr()->eq('n.is_event', 0));
        } elseif ($filter['type'] === 'event') {
            $qb->andWhere($qb->expr()->eq('n.is_event', 1));
        }

        if ($filter['status'] === 'active') {
            $qb->andWhere($qb->expr()->eq('n.hidden', 0));
        } elseif ($filter['status'] === 'hidden') {
            $qb->andWhere($qb->expr()->eq('n.hidden', 1));
        } elseif ($filter['status'] === 'top') {
            $qb->andWhere($qb->expr()->eq('n.istopnews', 1));
        }

        if ($filter['storagePid'] !== '' && ctype_digit($filter['storagePid'])) {
            $qb->andWhere(
                $qb->expr()->eq('n.pid', $qb->createNamedParameter((int)$filter['storagePid'], Connection::PARAM_INT))
            );
        }

        if ($filter['dateFrom'] !== '') {
            $tsFrom = strtotime($filter['dateFrom'] . ' 00:00:00');
            if ($tsFrom !== false) {
                $qb->andWhere($qb->expr()->gte('n.datetime', $qb->createNamedParameter($tsFrom, Connection::PARAM_INT)));
            }
        }
        if ($filter['dateTo'] !== '') {
            $tsTo = strtotime($filter['dateTo'] . ' 23:59:59');
            if ($tsTo !== false) {
                $qb->andWhere($qb->expr()->lte('n.datetime', $qb->createNamedParameter($tsTo, Connection::PARAM_INT)));
            }
        }

        if ($filter['quick'] === 'noCategory') {
            $qb->andWhere($qb->expr()->eq('n.categories', 0));
        } elseif ($filter['quick'] === 'hidden') {
            $qb->andWhere($qb->expr()->eq('n.hidden', 1));
        } elseif ($filter['quick'] === 'top') {
            $qb->andWhere($qb->expr()->eq('n.istopnews', 1));
        } elseif ($filter['quick'] === 'upcomingEvents') {
            $qb->andWhere(
                $qb->expr()->eq('n.is_event', 1),
                $qb->expr()->gte('n.datetime', $qb->createNamedParameter(time(), Connection::PARAM_INT))
            );
        } elseif ($filter['quick'] === 'noFiles') {
            $qb->andWhere($qb->expr()->eq('n.fal_related_files', 0));
        }

        return $qb;
    }

    /**
     * @param int[] $storagePids
     * @return array<string, int>
     */
    private function fetchStats(int $templatesPid, array $storagePids = []): array
    {
        $conn = $this->connectionPool->getConnectionForTable(self::TABLE_NEWS);
        $qb = $conn->createQueryBuilder();
        $qb->getRestrictions()->removeAll()->add(GeneralUtility::makeInstance(DeletedRestriction::class));
        $now = time();

        $qb->selectLiteral(
            'COUNT(*) AS total',
            'SUM(hidden = 0) AS active',
            'SUM(hidden = 1) AS hidden',
            'SUM(istopnews = 1) AS top',
            'SUM(is_event = 1) AS events',
            'SUM(is_event = 1 AND datetime >= ' . $qb->createNamedParameter($now, Connection::PARAM_INT) . ') AS upcomingEvents',
            'SUM(categories = 0) AS noCategory'
        )
            ->from(self::TABLE_NEWS)
            ->where($qb->expr()->eq('sys_language_uid', 0));

        if (!empty($storagePids)) {
            $qb->andWhere($qb->expr()->in('pid', $qb->createNamedParameter($storagePids, Connection::PARAM_INT_ARRAY)));
        } elseif ($templatesPid > 0) {
            $qb->andWhere($qb->expr()->neq('pid', $qb->createNamedParameter($templatesPid, Connection::PARAM_INT)));
        }

        $row = $qb->executeQuery()->fetchAssociative();

        return [
            'total' => (int)($row['total'] ?? 0),
            'active' => (int)($row['active'] ?? 0),
            'hidden' => (int)($row['hidden'] ?? 0),
            'top' => (int)($row['top'] ?? 0),
            'events' => (int)($row['events'] ?? 0),
            'upcomingEvents' => (int)($row['upcomingEvents'] ?? 0),
            'noCategory' => (int)($row['noCategory'] ?? 0),
        ];
    }

    /**
     * @param int[] $storagePids
     * @return array<int, array<string, mixed>>
     */
    private function fetchStorageFolders(int $templatesPid, array $storagePids = []): array
    {
        $qb = $this->connectionPool->getQueryBuilderForTable(self::TABLE_NEWS);
        $qb->getRestrictions()->removeAll()->add(GeneralUtility::makeInstance(DeletedRestriction::class));
        $qb->select('n.pid AS uid')
            ->addSelectLiteral('COALESCE(p.title, CONCAT("PID ", n.pid)) AS title')
            ->addSelectLiteral('COUNT(n.uid) AS cnt')
            ->from(self::TABLE_NEWS, 'n')
            ->leftJoin('n', self::TABLE_PAGES, 'p', $qb->expr()->eq('p.uid', 'n.pid'))
            ->where($qb->expr()->eq('n.sys_language_uid', 0))
            ->groupBy('n.pid', 'p.title')
            ->orderBy('cnt', 'DESC');

        if (!empty($storagePids)) {
            $qb->andWhere($qb->expr()->in('n.pid', $qb->createNamedParameter($storagePids, Connection::PARAM_INT_ARRAY)));
        } elseif ($templatesPid > 0) {
            $qb->andWhere($qb->expr()->neq('n.pid', $qb->createNamedParameter($templatesPid, Connection::PARAM_INT)));
        }

        return $qb->executeQuery()->fetchAllAssociative();
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function fetchCategories(): array
    {
        $conn = $this->connectionPool->getConnectionForTable(self::TABLE_CATEGORY);
        $rows = $conn->executeQuery(
            'SELECT c.uid, c.parent, c.title
             FROM ' . self::TABLE_CATEGORY . ' c
             WHERE c.deleted = 0 AND c.hidden = 0 AND c.sys_language_uid = 0
             ORDER BY (c.parent = 0) DESC, c.parent ASC, c.sorting ASC, c.uid ASC'
        )->fetchAllAssociative();

        $out = [];
        foreach ($rows as $r) {
            $label = (int)$r['parent'] > 0 ? '— ' . (string)$r['title'] : (string)$r['title'];
            $out[] = [
                'uid' => (int)$r['uid'],
                'parent' => (int)$r['parent'],
                'title' => (string)$r['title'],
                'label' => $label,
            ];
        }
        return $out;
    }

    /**
     * @param int[] $uids
     * @return array<int, array<int, array<string, mixed>>>
     */
    private function fetchCategoriesForNews(array $uids): array
    {
        if (empty($uids)) {
            return [];
        }
        $conn = $this->connectionPool->getConnectionForTable(self::TABLE_CATEGORY_MM);
        $rows = $conn->executeQuery(
            'SELECT m.uid_foreign AS news_uid, c.uid, c.title
             FROM ' . self::TABLE_CATEGORY_MM . ' m
             JOIN ' . self::TABLE_CATEGORY . ' c ON c.uid = m.uid_local
             WHERE m.tablenames = ? AND m.fieldname = ? AND c.deleted = 0 AND m.uid_foreign IN (?)
             ORDER BY c.sorting ASC, c.uid ASC',
            [self::TABLE_NEWS, 'categories', $uids],
            [Connection::PARAM_STR, Connection::PARAM_STR, Connection::PARAM_INT_ARRAY]
        )->fetchAllAssociative();

        $map = [];
        foreach ($rows as $r) {
            $cid = (int)$r['uid'];
            $colors = self::CATEGORY_COLORS[$cid] ?? ['bg' => '#eef0f1', 'ink' => '#495057'];
            $map[(int)$r['news_uid']][] = [
                'uid' => $cid,
                'title' => (string)$r['title'],
                'bg' => $colors['bg'],
                'ink' => $colors['ink'],
            ];
        }
        return $map;
    }

    /**
     * @param int[] $uids
     * @return array<int, array<int, array<string, mixed>>>
     */
    private function fetchFilesForNews(array $uids): array
    {
        if (empty($uids)) {
            return [];
        }
        $conn = $this->connectionPool->getConnectionForTable(self::TABLE_FILE_REF);
        $rows = $conn->executeQuery(
            'SELECT r.uid_foreign AS news_uid, f.name
             FROM ' . self::TABLE_FILE_REF . ' r
             JOIN ' . self::TABLE_FILE . ' f ON f.uid = r.uid_local
             WHERE r.tablenames = ? AND r.fieldname = ? AND r.deleted = 0 AND r.uid_foreign IN (?)
             ORDER BY r.sorting_foreign ASC, r.uid ASC',
            [self::TABLE_NEWS, 'fal_related_files', $uids],
            [Connection::PARAM_STR, Connection::PARAM_STR, Connection::PARAM_INT_ARRAY]
        )->fetchAllAssociative();

        $map = [];
        foreach ($rows as $r) {
            $map[(int)$r['news_uid']][] = ['name' => (string)$r['name']];
        }
        return $map;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function fetchSingleNews(int $uid): ?array
    {
        if ($uid <= 0) {
            return null;
        }
        $conn = $this->connectionPool->getConnectionForTable(self::TABLE_NEWS);
        $row = $conn->executeQuery(
            'SELECT uid, pid, title, hidden, istopnews FROM ' . self::TABLE_NEWS . ' WHERE uid = ? AND deleted = 0',
            [$uid],
            [Connection::PARAM_INT]
        )->fetchAssociative();
        return $row ?: null;
    }

    private function buildFrontendPreviewUrl(int $uid, bool $isEvent): string
    {
        try {
            $detailPid = $isEvent
                ? (int)$this->getSiteSetting('sparkint.news.eventDetailPid', self::EVENT_DETAIL_PID)
                : (int)$this->getSiteSetting('sparkint.news.detailPid', self::NEWS_DETAIL_PID);
            $site = $this->siteFinder->getSiteByPageId($detailPid);
            $base = rtrim((string)$site->getBase(), '/');
            if ($isEvent) {
                return $base . '/novosti-i-dogadaji/dogadjaji/dogadjaj/' . $uid;
            }
            return $base . '/novosti-i-dogadaji/obavjestenje/' . $uid;
        } catch (\Throwable) {
            return '';
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function buildPagination(int $currentPage, int $totalPages): array
    {
        $maxLinks = 5;
        $delta = (int)floor($maxLinks / 2);
        $start = max(1, $currentPage - $delta);
        $end = min($totalPages, $start + $maxLinks - 1);
        $start = max(1, $end - $maxLinks + 1);

        return [
            'pages' => range($start, $end),
            'firstPage' => 1,
            'lastPage' => $totalPages,
            'prevPage' => $currentPage > 1 ? $currentPage - 1 : null,
            'nextPage' => $currentPage < $totalPages ? $currentPage + 1 : null,
            'showFirst' => $start > 1,
            'showStartEllipsis' => $start > 2,
            'showEndEllipsis' => $end < $totalPages - 1,
            'showLast' => $end < $totalPages,
        ];
    }

    private function addDocHeaderButtons(ModuleTemplate $moduleTemplate, int $storagePid, string $returnUrl, string $activeView): void
    {
        $buttonBar = $moduleTemplate->getDocHeaderComponent()->getButtonBar();

        $newUrl = (string)$this->backendUriBuilder->buildUriFromRoute('record_edit', [
            'edit' => [self::TABLE_NEWS => [$storagePid => 'new']],
            'defVals' => $activeView === 'templates'
                ? [self::TABLE_NEWS => ['hidden' => 1, 'datetime' => time()]]
                : [],
            'returnUrl' => $returnUrl,
        ]);
        $newButton = $buttonBar->makeLinkButton()
            ->setHref($newUrl)
            ->setTitle($activeView === 'templates' ? 'Novi šablon' : 'Nova vijest')
            ->setShowLabelText(true)
            ->setIcon($this->iconFactory->getIcon('actions-add', Icon::SIZE_SMALL));
        $buttonBar->addButton($newButton, ButtonBar::BUTTON_POSITION_LEFT, 1);

        $reloadButton = $buttonBar->makeLinkButton()
            ->setHref($returnUrl)
            ->setTitle('Osvježi')
            ->setIcon($this->iconFactory->getIcon('actions-refresh', Icon::SIZE_SMALL));
        $buttonBar->addButton($reloadButton, ButtonBar::BUTTON_POSITION_RIGHT, 1);
    }

    private function safeReturnUrl(string $returnUrl): string
    {
        if ($returnUrl !== '' && str_starts_with($returnUrl, '/typo3/')) {
            return $returnUrl;
        }
        return (string)$this->backendUriBuilder->buildUriFromRoute('web_spark_news');
    }

    protected function getBackendUser(): BackendUserAuthentication
    {
        return $GLOBALS['BE_USER'];
    }
}
