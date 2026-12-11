<?php

declare(strict_types=1);

/*
 * This file is part of the Thelia package.
 * http://www.thelia.net
 *
 * (c) OpenStudio <info@thelia.net>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Thelia\Core\Template\Loop;

use Propel\Runtime\ActiveQuery\Criteria;
use Propel\Runtime\ActiveQuery\ModelCriteria;
use Symfony\Component\Clock\Clock;
use Thelia\Core\Template\Element\BaseI18nLoop;
use Thelia\Core\Template\Element\LoopResult;
use Thelia\Core\Template\Element\LoopResultRow;
use Thelia\Core\Template\Element\PropelSearchLoopInterface;
use Thelia\Core\Template\Element\SearchLoopInterface;
use Thelia\Core\Template\Element\StandardI18nFieldsSearchTrait;
use Thelia\Core\Template\Loop\Argument\Argument;
use Thelia\Core\Template\Loop\Argument\ArgumentCollection;
use Thelia\Domain\CMS\Publication\ContentFolderPublicationRule;
use Thelia\Model\Content as ContentModel;
use Thelia\Model\ContentFolderQuery;
use Thelia\Model\ContentQuery;
use Thelia\Model\FolderQuery;
use Thelia\Model\Map\ContentFolderTableMap;
use Thelia\Model\Map\ContentTableMap;
use Thelia\Type\BooleanOrBothType;
use Thelia\Type\EnumListType;
use Thelia\Type\TypeCollection;

/**
 * Content loop.
 *
 * Class Content
 *
 * @author Etienne Roudeix <eroudeix@openstudio.fr>
 *
 * @method int[]       getId()
 * @method int[]       getFolder()
 * @method int[]       getFolderDefault()
 * @method bool        getCurrent()
 * @method bool        getCurrentFolder()
 * @method bool        getWithPrevNextInfo()
 * @method int         getDepth()
 * @method bool|string getVisible()
 * @method string      getTitle()
 * @method string[]    getOrder()
 * @method int[]       getExclude()
 * @method int[]       getExcludeFolder()
 */
class Content extends BaseI18nLoop implements PropelSearchLoopInterface, SearchLoopInterface
{
    use StandardI18nFieldsSearchTrait;

    protected $timestampable = true;
    protected $versionable = true;

    protected readonly ContentFolderPublicationRule $folderPublicationRule;

    /**
     * Optional so that a loop of a module extending this one, declared in its
     * `config.xml` and built with `new` rather than by the container, keeps working.
     */
    public function __construct(?ContentFolderPublicationRule $folderPublicationRule = null)
    {
        $this->folderPublicationRule = $folderPublicationRule ?? new ContentFolderPublicationRule(Clock::get());
    }

    protected function getArgDefinitions(): ArgumentCollection
    {
        return new ArgumentCollection(
            Argument::createIntListTypeArgument('id'),
            Argument::createIntListTypeArgument('folder'),
            Argument::createIntListTypeArgument('folder_default'),
            Argument::createBooleanTypeArgument('current'),
            Argument::createBooleanTypeArgument('current_folder'),
            Argument::createBooleanTypeArgument('with_prev_next_info', false),
            Argument::createIntTypeArgument('depth', 1),
            Argument::createBooleanOrBothTypeArgument('visible', 1),
            Argument::createAnyTypeArgument('title'),
            new Argument(
                'order',
                new TypeCollection(
                    new EnumListType(
                        [
                            'id', 'id_reverse',
                            'alpha', 'alpha-reverse', 'alpha_reverse',
                            'manual', 'manual_reverse',
                            'visible', 'visible_reverse',
                            'random',
                            'given_id',
                            'created', 'created_reverse',
                            'updated', 'updated_reverse',
                            'position', 'position_reverse',
                        ],
                    ),
                ),
                'alpha',
            ),
            Argument::createIntListTypeArgument('exclude'),
            Argument::createIntListTypeArgument('exclude_folder'),
        );
    }

    /**
     * @return array of available field to search in
     */
    public function getSearchIn(): array
    {
        return $this->getStandardI18nSearchFields();
    }

    public function doSearch(ModelCriteria $search, string $searchTerm, array $searchIn, string $searchCriteria): void
    {
        $search->_and();

        $this->addStandardI18nSearch($search, $searchTerm, $searchCriteria, $searchIn);
    }

    public function buildModelCriteria(): ModelCriteria
    {
        $search = ContentQuery::create();

        /* manage translations */
        $this->configureI18nProcessing($search, ['TITLE', 'CHAPO', 'DESCRIPTION', 'POSTSCRIPTUM', 'META_TITLE', 'META_DESCRIPTION', 'META_KEYWORDS']);

        $id = $this->getId();

        if (null !== $id) {
            $search->filterById($id, Criteria::IN);
        }

        $manualOrderAllowed = false;

        if (null !== $folderDefault = $this->getFolderDefault()) {
            // Select the contents which have $folderDefault as the default folder.
            $search
                ->useContentFolderQuery('FolderSelect')
                ->filterByDefaultFolder(true)
                ->filterByFolderId($folderDefault, Criteria::IN)
                ->endUse();

            $this->keepOneFolderRowPerContent($search, $folderDefault, true);

            // We can only sort by position if we have a single folder ID
            $manualOrderAllowed = (1 === \count($folderDefault));
        } elseif (null !== $folderIdList = $this->getFolder()) {
            // Select all content which have one of the required folders as the default one, or an associated one
            $depth = $this->getDepth();

            $allFolderIDs = FolderQuery::getFolderTreeIds($folderIdList, (int) $depth);

            $search
                ->useContentFolderQuery('FolderSelect')
                ->filterByFolderId($allFolderIDs, Criteria::IN)
                ->endUse();

            $this->keepOneFolderRowPerContent($search, $allFolderIDs, false);

            // We can only sort by position if we have a single folder ID, with a depth of 1
            $manualOrderAllowed = (1 === (int) $depth && 1 === \count($folderIdList));
        } else {
            $search
                ->leftJoinContentFolder('FolderSelect')
                ->addJoinCondition('FolderSelect', '`FolderSelect`.DEFAULT_FOLDER = 1');

            $this->keepOneFolderRowPerContent($search, null, true);
        }

        $search->withColumn(
            "CAST(CASE WHEN ISNULL(`FolderSelect`.POSITION) THEN '".\PHP_INT_MAX."' ELSE `FolderSelect`.POSITION END AS SIGNED)",
            'position_delegate',
        );
        $search->withColumn('`FolderSelect`.FOLDER_ID', 'default_folder_id');
        $search->withColumn('`FolderSelect`.DEFAULT_FOLDER', 'is_default_folder');

        $current = $this->getCurrent();

        if (true === $current) {
            $search->filterById($this->requestParameter('content_id'));
        } elseif (false === $current) {
            $search->filterById($this->requestParameter('content_id'), Criteria::NOT_IN);
        }

        // Filters on one row of content_folder, read in an EXISTS: joined, they returned
        // the content once per matching folder.
        $folderFilters = [];

        $current_folder = $this->getCurrentFolder();

        if (true === $current_folder) {
            $current = ContentQuery::create()->findPk($this->requestParameter('content_id'));

            $folderFilters[] = [$current->getFolders(), Criteria::IN];
        } elseif (false === $current_folder) {
            $current = ContentQuery::create()->findPk($this->requestParameter('content_id'));

            $folderFilters[] = [$current->getFolders(), Criteria::NOT_IN];
        }

        $visible = $this->getVisible();

        if (BooleanOrBothType::ANY !== $visible) {
            $search->filterByVisible($visible ? 1 : 0);

            // The visible contents are the ones the shop shows, and a content whose default
            // folder is not online yet is not shown, whatever its own flag: listing it would
            // hand out a title and a link that answers 404. The hidden ones and "any", asked
            // by a back office or a module to see every row, are left as they are.
            if ($visible) {
                $search->where($this->folderPublicationRule->outsideAnUnreleasedFolderClause(ContentTableMap::COL_ID));
            }
        }

        $title = $this->getTitle();

        if (null !== $title) {
            $this->addSearchInI18nColumn($search, 'TITLE', Criteria::LIKE, '%'.$title.'%');
        }

        $exclude = $this->getExclude();

        if (null !== $exclude) {
            $search->filterById($exclude, Criteria::NOT_IN);
        }

        $exclude_folder = $this->getExcludeFolder();

        if (null !== $exclude_folder) {
            $folderFilters[] = [
                FolderQuery::create()->filterById($exclude_folder, Criteria::IN)->find(),
                Criteria::NOT_IN,
            ];
        }

        if ([] !== $folderFilters) {
            $folderFilterQuery = $search->useContentFolderExistsQuery('FolderFilter');

            foreach ($folderFilters as [$folders, $comparison]) {
                $folderFilterQuery->filterByFolder($folders, $comparison);
            }

            $folderFilterQuery->endUse();
        }

        $orders = $this->getOrder();
        $random = false;

        foreach ($orders as $order) {
            switch ($order) {
                case 'id':
                    $search->orderById(Criteria::ASC);
                    break;
                case 'id_reverse':
                    $search->orderById(Criteria::DESC);
                    break;
                case 'alpha':
                    $search->addAscendingOrderByColumn('i18n_TITLE');
                    break;
                case 'alpha-reverse':
                case 'alpha_reverse':
                    $search->addDescendingOrderByColumn('i18n_TITLE');
                    break;
                case 'manual':
                    if (!$manualOrderAllowed) {
                        throw new \InvalidArgumentException('Manual order cannot be set without single folder argument');
                    }

                    $search->addAscendingOrderByColumn('position_delegate');
                    break;
                case 'manual_reverse':
                    if (!$manualOrderAllowed) {
                        throw new \InvalidArgumentException('Manual order cannot be set without single folder argument');
                    }

                    $search->addDescendingOrderByColumn('position_delegate');
                    break;
                case 'given_id':
                    if (null === $id) {
                        throw new \InvalidArgumentException('Given_id order cannot be set without `id` argument');
                    }

                    foreach ($id as $singleId) {
                        $givenIdMatched = 'given_id_matched_'.$singleId;
                        $search->withColumn(ContentTableMap::COL_ID.\sprintf("='%d'", $singleId), $givenIdMatched);
                        $search->orderBy($givenIdMatched, Criteria::DESC);
                    }

                    break;
                case 'visible':
                    $search->orderByVisible(Criteria::ASC);
                    break;
                case 'visible_reverse':
                    $search->orderByVisible(Criteria::DESC);
                    break;
                case 'random':
                    $search->clearOrderByColumns();
                    $search->addAscendingOrderByColumn('RAND()');
                    $random = true;
                    break 2;
                case 'created':
                    $search->addAscendingOrderByColumn('created_at');
                    break;
                case 'created_reverse':
                    $search->addDescendingOrderByColumn('created_at');
                    break;
                case 'updated':
                    $search->addAscendingOrderByColumn('updated_at');
                    break;
                case 'updated_reverse':
                    $search->addDescendingOrderByColumn('updated_at');
                    break;
                case 'position':
                    $search->addAscendingOrderByColumn('position_delegate');
                    break;
                case 'position_reverse':
                    $search->addDescendingOrderByColumn('position_delegate');
                    break;
            }
        }

        // One row per content comes from the joins themselves (see keepOneFolderRowPerContent()),
        // not from a GROUP BY over columns the query does not aggregate, which a session keeping
        // ONLY_FULL_GROUP_BY refuses. That GROUP BY also left the rows in id order before the
        // ORDER BY: ties keep that order.
        if (!$random) {
            $search->addAscendingOrderByColumn(ContentTableMap::COL_ID);
        }

        return $search;
    }

    /**
     * Joined as FolderSelect, a content held by several of the folders the join keeps
     * would come back once per folder: the join keeps the row of the one with the lowest
     * id, where the GROUP BY this replaces let the server read any of them.
     *
     * @param list<int>|null $folderIds the folders the join is limited to, null for any
     */
    private function keepOneFolderRowPerContent(ContentQuery $search, ?array $folderIds, bool $defaultFolderOnly): void
    {
        $conditions = [];

        if ($defaultFolderOnly) {
            $conditions[] = '`folder_pick`.DEFAULT_FOLDER = 1';
        }

        if (null !== $folderIds) {
            if ([] === $folderIds) {
                // filterByFolderId() already keeps no row at all.
                return;
            }

            $conditions[] = '`folder_pick`.FOLDER_ID IN ('.implode(',', array_map('intval', $folderIds)).')';
        }

        $conditions[] = '`folder_pick`.CONTENT_ID = `FolderSelect`.CONTENT_ID';

        $search->addJoinCondition(
            'FolderSelect',
            \sprintf(
                '`FolderSelect`.FOLDER_ID = (SELECT MIN(`folder_pick`.FOLDER_ID) FROM `%s` `folder_pick` WHERE %s)',
                ContentFolderTableMap::TABLE_NAME,
                implode(' AND ', $conditions),
            ),
        );
    }

    public function parseResults(LoopResult $loopResult): LoopResult
    {
        /** @var ContentModel $content */
        foreach ($loopResult->getResultDataCollection() as $content) {
            $loopResultRow = new LoopResultRow($content);

            if ((bool) $content->getVirtualColumn('is_default_folder')) {
                $defaultFolderId = $content->getVirtualColumn('default_folder_id');
            } else {
                $defaultFolderId = $content->getDefaultFolderId();
            }

            $loopResultRow->set('ID', $content->getId())
                ->set('IS_TRANSLATED', $content->getVirtualColumn('IS_TRANSLATED'))
                ->set('LOCALE', $this->locale)
                ->set('TITLE', $content->getVirtualColumn('i18n_TITLE'))
                ->set('CHAPO', $content->getVirtualColumn('i18n_CHAPO'))
                ->set('DESCRIPTION', $content->getVirtualColumn('i18n_DESCRIPTION'))
                ->set('POSTSCRIPTUM', $content->getVirtualColumn('i18n_POSTSCRIPTUM'))
                ->set('URL', $this->getReturnUrl() ? $content->getUrl($this->locale) : null)
                ->set('META_TITLE', $content->getVirtualColumn('i18n_META_TITLE'))
                ->set('META_DESCRIPTION', $content->getVirtualColumn('i18n_META_DESCRIPTION'))
                ->set('META_KEYWORDS', $content->getVirtualColumn('i18n_META_KEYWORDS'))
                ->set('POSITION', $content->getVirtualColumn('position_delegate'))
                ->set('DEFAULT_FOLDER', $defaultFolderId)
                ->set('VISIBLE', $content->getVisible());
            $this->addOutputFields($loopResultRow, $content);

            $this->findNextPrev($loopResultRow, $content, $defaultFolderId);

            $loopResult->addRow($loopResultRow);
        }

        return $loopResult;
    }

    private function findNextPrev(LoopResultRow $loopResultRow, ContentModel $content, int $defaultFolderId): void
    {
        if ($this->getWithPrevNextInfo()) {
            $contentFolder = ContentFolderQuery::create()
                ->filterByFolderId($defaultFolderId)
                ->filterByContentId($content->getId())
                ->findOne();

            $currentPosition = null !== $contentFolder ? $contentFolder->getPosition() : 0;

            // Find previous and next content
            $previousQuery = ContentFolderQuery::create()
                ->filterByFolderId($defaultFolderId)
                ->filterByPosition($currentPosition, Criteria::LESS_THAN);

            $nextQuery = ContentFolderQuery::create()
                ->filterByFolderId($defaultFolderId)
                ->filterByPosition($currentPosition, Criteria::GREATER_THAN);

            if (!$this->getBackendContext()) {
                $previousQuery->useContentQuery()
                    ->filterByVisible(true)
                    ->endUse();

                $previousQuery->useContentQuery()
                    ->filterByVisible(true)
                    ->endUse();
            }

            $previous = $previousQuery
                ->orderByPosition(Criteria::DESC)
                ->findOne();

            $next = $nextQuery
                ->orderByPosition(Criteria::ASC)
                ->findOne();

            $loopResultRow
                ->set('HAS_PREVIOUS', null !== $previous ? 1 : 0)
                ->set('HAS_NEXT', null !== $next ? 1 : 0)
                ->set('PREVIOUS', null !== $previous ? $previous->getContentId() : -1)
                ->set('NEXT', null !== $next ? $next->getContentId() : -1);
        }
    }
}
