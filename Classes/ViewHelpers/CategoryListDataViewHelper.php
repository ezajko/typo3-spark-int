<?php

declare(strict_types=1);

namespace RootBa\SparkInt\ViewHelpers;

use TYPO3\CMS\Core\Context\Context;
use TYPO3\CMS\Core\Database\Connection;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Utility\GeneralUtility;
use TYPO3Fluid\Fluid\Core\ViewHelper\AbstractViewHelper;

/**
 * Returns category data with news counts independent of sys_category translations.
 */
class CategoryListDataViewHelper extends AbstractViewHelper
{
    protected $escapeOutput = false;

    public function initializeArguments(): void
    {
        $this->registerArgument('categories', 'string', 'Comma-separated category UIDs', false, '');
        $this->registerArgument('eventOnly', 'bool', 'Count only event records', false, false);
    }

    public function render(): array
    {
        $ids = array_values(array_filter(array_map('intval', explode(',', (string)$this->arguments['categories']))));
        if ($ids === []) {
            return [];
        }

        $connection = GeneralUtility::makeInstance(ConnectionPool::class)
            ->getConnectionForTable('sys_category');
        $languageUid = (int)GeneralUtility::makeInstance(Context::class)
            ->getPropertyFromAspect('language', 'contentId', 0);
        $eventOnly = (bool)$this->arguments['eventOnly'];

        $categoryQuery = $connection->createQueryBuilder();
        $categoryQuery
            ->select('c.uid')
            ->addSelectLiteral('COALESCE(t.title, c.title) AS title')
            ->from('sys_category', 'c')
            ->leftJoin(
                'c',
                'sys_category',
                't',
                't.l10n_parent = c.uid AND t.sys_language_uid = ' . $languageUid . ' AND t.deleted = 0 AND t.hidden = 0'
            )
            ->where(
                $categoryQuery->expr()->in('c.uid', $categoryQuery->createNamedParameter($ids, Connection::PARAM_INT_ARRAY)),
                $categoryQuery->expr()->eq('c.deleted', 0),
                $categoryQuery->expr()->eq('c.hidden', 0)
            );
        $rows = $categoryQuery->executeQuery()->fetchAllAssociative();

        $titles = [];
        foreach ($rows as $row) {
            $titles[(int)$row['uid']] = (string)$row['title'];
        }

        $result = [];
        foreach ($ids as $categoryUid) {
            if (!isset($titles[$categoryUid])) {
                continue;
            }

            $countQuery = $connection->createQueryBuilder();
            $countQuery
                ->selectLiteral('COUNT(DISTINCT n.uid)')
                ->from('sys_category_record_mm', 'mm')
                ->join(
                    'mm',
                    'tx_news_domain_model_news',
                    'n',
                    'n.uid = mm.uid_foreign'
                )
                ->where(
                    $countQuery->expr()->eq('mm.uid_local', $countQuery->createNamedParameter($categoryUid, Connection::PARAM_INT)),
                    $countQuery->expr()->eq('mm.tablenames', $countQuery->createNamedParameter('tx_news_domain_model_news')),
                    $countQuery->expr()->eq('mm.fieldname', $countQuery->createNamedParameter('categories')),
                    $countQuery->expr()->eq('n.deleted', 0),
                    $countQuery->expr()->eq('n.hidden', 0),
                    $countQuery->expr()->eq('n.sys_language_uid', $countQuery->createNamedParameter($languageUid, Connection::PARAM_INT))
                );
            if ($eventOnly) {
                $countQuery->andWhere($countQuery->expr()->eq('n.is_event', 1));
            }
            $count = (int)$countQuery->executeQuery()->fetchOne();
            if ($count === 0) {
                continue;
            }

            $result[] = [
                'uid' => $categoryUid,
                'title' => $titles[$categoryUid],
                'count' => $count,
            ];
        }

        return $result;
    }
}
