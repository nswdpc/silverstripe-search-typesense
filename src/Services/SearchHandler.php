<?php

namespace NSWDPC\Search\Typesense\Services;

use NSWDPC\Search\Typesense\Models\TypesenseSearchCollection as Collection;
use NSWDPC\Search\Typesense\Jobs\DeleteJob;
use NSWDPC\Search\Typesense\Jobs\UpsertJob;
use NSWDPC\Search\Typesense\Models\Result;
use NSWDPC\Search\Typesense\Models\SearchResults;
use SilverStripe\Core\ClassInfo;
use SilverStripe\Core\Config\Configurable;
use SilverStripe\Core\Injector\Injectable;
use SilverStripe\Core\Injector\Injector;
use SilverStripe\Model\List\ArrayList;
use SilverStripe\ORM\DataList;
use SilverStripe\ORM\DataObject;
use SilverStripe\Model\ModelData;
use Typesense\Client as TypesenseClient;

/**
 * Typesense search handler
 */
class SearchHandler
{
    use Configurable;
    use Injectable;

    public const MAX_PER_PAGE = 250;

    public const DEFAULT_PER_PAGE = 10;

    private static bool $log_queries = false;

    private static string $log_level = "INFO";

    protected string $startVarName = 'start';

    public function __construct(string $startVarName = 'start')
    {
        if ($startVarName === '') {
            throw new \InvalidArgumentException('Start var name cannot be an empty string');
        }

        $this->startVarName = $startVarName;
    }

    public function getStartVarName(): string
    {
        return $this->startVarName;
    }

    public static function escapeString(string $string): string
    {
        return self::filterByEscape($string);
    }

    /**
     * Pulled from the SDK in 6.1.x
     * Ref: https://github.com/typesense/typesense-php/blob/v6.1.0-RC2/src/FilterBy.php
     */
    private static function filterByEscape(string|int|float|bool $value): string
    {
        return match (true) {
            is_string($value) => '`' . str_replace('`', '\\`', $value) . '`',
            is_bool($value) => $value ? 'true' : 'false',
            default => (string) $value,
        };
    }


    public static function escapeArray(array $array): array
    {
        $result = [];
        foreach ($array as $string) {
            if (!is_string($string)) {
                continue;
            }

            $result[] = self::escapeString($string);
        }

        return $result;
    }

    /**
     * Get the Typesense search client from the Typesense SDK
     * Provide a search scope and search only API key to return a client using that scoped API key
     * If no key is provided, no client is returned.
     * @param string $searchOnlyApiKey a Typesense search-only API key
     * @param array $searchScope a Typesense scope
     */
    protected static function getSearchClient(string $searchOnlyApiKey = '', array $searchScope = []): ?TypesenseClient
    {
        if ($searchOnlyApiKey === '') {
            return null;
        }

        $manager = Injector::inst()->get(ClientManager::class);
        if ($searchScope !== []) {
            $scopedApiKey = ScopedSearch::getScopedApiKey($searchOnlyApiKey, $searchScope);
            return $manager->getConfiguredClientForApiKey($scopedApiKey);
        }

        return $manager->getConfiguredClientForApiKey($searchOnlyApiKey);
    }

    /**
     * BC method pointing at getSearchClient()
     */
    protected static function getClient(string $searchOnlyApiKey = '', array $searchScope = []): ?TypesenseClient
    {
        return static::getSearchClient($searchOnlyApiKey, $searchScope);
    }

    /**
     * Returns a Typesense client for conducting management operations
     */
    protected static function getManagementClient(array $clientOptions = []): TypesenseClient
    {
        $manager = Injector::inst()->get(ClientManager::class);
        return $manager->getConfiguredClient($clientOptions);
    }

    /**
     * do a search using the input values from a form and the model used for configuration
     * @param Collection $collection search in this collection
     * @param array|string $searchQuery search with this query or using an array of query data
     * @param int $pageStart the start offset for the results, e.g 0, 10, 20 for 10 results per page
     * @param int $perPage the number of items per page, cannot be more than 250. If <= 0 the default of 10 is used
     * @param array $searchScope a Typesense search scope to be merged into the search parameters. The scope is an array of search parameters
     * @param string $searchOnlyApiKey an optional search-only API key for this particular search
     */
    public function doSearch(Collection $collection, array|string $searchQuery, int $pageStart = 0, int $perPage = 10, array $searchScope = [], string $searchOnlyApiKey = ''): ?SearchResults
    {

        $collectionName = trim((string)$collection->Name);

        if ($collectionName === '') {
            return null;
        }

        // Client
        $client = static::getSearchClient($searchOnlyApiKey, $searchScope);
        if (is_null($client)) {
            return null;
        }

        // query by handling
        $queryBy = '';
        $fieldsForSearch = $collection->getCollectionFieldsForQueryBy();
        if (!isset($searchScope['query_by'])) {
            $queryBy = implode(",", $fieldsForSearch);
        } elseif (is_string($searchScope['query_by'])) {
            $queryBy = trim($searchScope['query_by']);
        }

        $search = [];
        if (is_string($searchQuery)) {
            // basic string search on multiple fields
            $searchParameters = [
                'q' => self::escapeString($searchQuery)
            ];
            if ($queryBy !== '') {
                $searchParameters['query_by'] = $queryBy;
            }
        } else {
            // array of search queries
            // Search in all fields and filter by fields
            // Note that this currently only supports basic OR and string matching
            $searchParameters = [
                'q' => '*'
            ];
            if ($queryBy !== '') {
                $searchParameters['query_by'] = $queryBy;
            }

            $filterBy = [];
            foreach ($searchQuery as $field => $value) {
                if (is_string($field) && in_array($field, $fieldsForSearch)) {
                    //TODO operations
                    $filterBy[] = $field . ":*" . self::escapeString($value) . "*";
                }
            }

            if ($filterBy !== []) {
                $searchParameters['filter_by'] = implode(" || ", $filterBy);
            }
        }

        // Work out pagination parameters
        $paginationParameters = $this->createPaginationParameters($pageStart, $perPage);
        // construct search parameters using the searchScope, allow derived parameters to override
        $searchParameters = array_merge($searchScope, $searchParameters, $paginationParameters);
        $this->logQuery($searchParameters, $collectionName);
        // fire the search off
        $results = $client->collections[$collectionName]->documents->search($searchParameters);
        // return results object
        return $this->createSearchResults($results, $paginationParameters['page'], $paginationParameters['per_page']);
    }

    /**
     * Carry out a union search - search in multiple collections using multiple filters
     * @param array $searches an array of searches to use in the 'searches' key of a multisearch
     * @param int $pageStart the start offset for the results, e.g 0, 10, 20 for 10 results per page
     * @param int $perPage the number of items per page, cannot be more than 250. If <= 0 the default of 10 is used
     * @param array $commonSearchParams search parameters applied to all searches
     * @param array $searchScope a custom search scope to apply
     * @param string $searchOnlyApiKey
     *
     * @return mixed
     */
    public function doUnionSearch(array $searches, int $pageStart = 0, int $perPage = 10, array $commonSearchParams = [], array $searchScope = [], string $searchOnlyApiKey = ''): ?SearchResults
    {

        // check if there is a search
        if ($searches === []) {
            return null;
        }

        $searchRequests = [
            'union' => true,
            'searches' => $searches
        ];

        // Work out pagination parameters
        $paginationParameters = $this->createPaginationParameters($pageStart, $perPage);

        // build common search params from the search scope
        $commonSearchParams = array_merge($searchScope, $commonSearchParams, $paginationParameters);

        $client = static::getSearchClient($searchOnlyApiKey, $searchScope);
        if (is_null($client)) {
            return [];
        }

        $this->logQuery($searchRequests);
        $results = $client->multiSearch->perform($searchRequests, $commonSearchParams);
        return $this->createSearchResults($results, $paginationParameters['page'], $paginationParameters['per_page']);

    }

    /**
     * Given a a page start and a per page count, return the typesense pagination values
     * The page number is calcualted based on the pageStart and perPage value
     * @param int $pageStart the start record for the page e.g 0, 10, 20
     * @param int $perPage the number of records per page e.g 10
     */
    protected function createPaginationParameters(int $pageStart, int $perPage): array
    {
        // pagination parameters
        // items per page
        $perPage = $this->setPerPage($perPage);
        // current page number (if perPage = 10, e.g 0 = 1, 1 = 2)
        $pageNumber = (int)(floor($pageStart / $perPage)) + 1;
        return [
            'page' => $pageNumber,
            'per_page' => $perPage
        ];
    }

    /**
     * Given the results of a Typesense search, return SearchResults (a PaginatedList)
     * @param array $results an array of results from Typesense
     * @param int $pageNumber the current page number of the results
     * @param int $perPage the number of results in the page
     */
    protected function createSearchResults(array $results, int $pageNumber, int $perPage): ?SearchResults
    {
        // handle results
        if (isset($results['hits']) && is_array($results['hits'])) {

            $list = ArrayList::create();
            foreach ($results['hits'] as $hit) {

                if (!isset($hit['document']) || !is_array($hit['document'])) {
                    // skip if no result returned
                    continue;
                }

                $list->push(
                    Result::create(
                        $hit['document'],
                        isset($hit['highlight']) && is_array($hit['highlight']) ? $hit['highlight'] : [],
                        isset($hit['highlights']) && is_array($hit['highlights']) ? $hit['highlights'] : [],
                        isset($hit['text_match']) && is_int($hit['text_match']) ? $hit['text_match'] : 0,
                        isset($hit['text_match_info']) && is_array($hit['text_match_info']) ? $hit['text_match_info'] : []
                    )
                );
            }

            $searchResults = SearchResults::create($list);
            $searchResults->setResultData($results, ['hits']);
            $searchResults->setPaginationGetVar($this->startVarName);
            // page length should be set before the current page number
            // as pageStart depends on pageLength
            $searchResults->setPageLength($perPage);
            $searchResults->setCurrentPage($pageNumber);// will set pageStart
            // total items found in the search (not total index size)
            $searchResults->setTotalItems($results['found']);

            return $searchResults;
        }

        return null;
    }

    /**
     * Log queries, if enabled
     */
    protected function logQuery(array $query, string $collectionName = ''): bool
    {
        if (!static::config()->get('log_queries')) {
            return false;
        }

        Logger::log("Typesense Query=" . json_encode(["query" => $query]), static::config()->get('log_level'));
        return true;
    }

    /**
     * Given a per page value, returns an amount within the accepted range
     * @param int $perPage a number of results per page
     */
    public function setPerPage(int $perPage): int
    {
        if ($perPage > 250) {
            $perPage = static::MAX_PER_PAGE;
        } elseif ($perPage <= 0) {
            $perPage = static::DEFAULT_PER_PAGE;
            // default used
        }

        return $perPage;
    }

    /**
     * Return all collections for a record, removing certain parent classes
     */
    public static function getCollectionsForRecord(DataObject $record): ?DataList
    {
        $ancestry = ClassInfo::ancestry($record, false);
        $ancestry = array_filter(
            $ancestry,
            // @phpstan-ignore notIdentical.alwaysTrue, notIdentical.alwaysTrue
            fn ($k, $v): true => $v !== DataObject::class && $v !== ModelData::class,
            ARRAY_FILTER_USE_BOTH
        );

        if ($ancestry === []) {
            return null;
        }

        return Collection::get()
            ->filter(['RecordClass' => $ancestry]);
    }

    /*
     * Return whether this record is linked to any collections
     */
    public static function isLinkedToCollections(DataObject $record): ?DataList
    {
        $collections = static::getCollectionsForRecord($record);
        if (is_null($collections) || $collections->count() === 0) {
            return null;
        }

        return $collections;
    }

    /**
     * Attempt to upsert this record to Typesense collections via a queued job
     */
    public static function upsertToTypesense(DataObject $record, bool $viaQueuedJob = false): bool
    {

        // Check if this record is linked to any collections
        if (!($collections = static::isLinkedToCollections($record)) instanceof \SilverStripe\ORM\DataList) {
            Logger::log("Attempt to upsert record #{$record->ID}/{$record->ClassName} not linked to any collections", "INFO");
            return false;
        }

        $includeInSearchIndex = Injector::inst()->get(IncludeInSearchIndex::class);
        if (!$includeInSearchIndex->check($record)) {
            Logger::log("Attempt to upsert record #{$record->ID}/{$record->ClassName} skipping as marked excluded", "INFO");
            return false;
        }

        if (!$viaQueuedJob) {
            // Direct upsert .. UpsertJob process calls this.
            $success = 0;
            $client = static::getManagementClient();
            foreach ($collections as $collection) {
                try {
                    if ($client->collections[$collection->Name]->exists()) {
                        $data = [];
                        /** @var \NSWDPC\Search\Typesense\Models\TypesenseSearchCollection $collection */
                        $collectionFields = $collection->getCollectionFields();
                        if ($record->hasMethod('getTypesenseDocument')) {
                            // See DocumentDataExtension
                            $data = $record->getTypesenseDocument($collectionFields);
                        } else {
                            // Try to get the document directly
                            $data = TypesenseDocument::get($record, $collectionFields);
                        }

                        if ($data !== []) {
                            $upsert = $client->collections[$collection->Name]->documents->upsert($data);
                            Logger::log("Upserted record #{$record->ID}/{$record->ClassName} to collection {$collection->Name}", "INFO");
                        } else {
                            Logger::log("The document for #{$record->ID}/{$record->ClassName} is empty and was not upserted", "INFO");
                        }

                        $success++;
                    }
                } catch (\Exception $exception) {
                    Logger::log($exception::class . ": failed to upsert #{$record->ID}/{$record->ClassName} to collection {$collection->Name}: " . $exception->getMessage(), "NOTICE");
                }
            }

            return $success === $collections->count();
        }

        // Upsert via job
        return UpsertJob::queueMyself($record);
    }

    /**
     * Delete this record from all linked collections via a queued job
     */
    public static function deleteFromTypesense(DataObject $record, bool $viaQueuedJob = false): bool
    {

        // Check if this record is linked to any collections
        if (!($collections = static::isLinkedToCollections($record)) instanceof \SilverStripe\ORM\DataList) {
            Logger::log("Attempt to delete record #{$record->ID}/{$record->ClassName} not linked to any collections", "INFO");
            return false;
        }

        $collectionNames = $collections->column('Name');

        if (!$viaQueuedJob) {
            // Direct delete .. DeleteJob process calls this.
            return static::deleteDocumentFromCollections((int) $record->ID, $collectionNames);
        }

        // delete via job
        return DeleteJob::queueMyself((int) $record->ID, $record::class, $collectionNames);
    }

    /**
     * Delete a document, by ID, from the given Typesense collections (by Name).
     * This does not require the local record to still exist, as only its ID is
     * required to remove the corresponding document from each collection.
     * @param string[] $collectionNames
     */
    public static function deleteDocumentFromCollections(int $recordId, array $collectionNames): bool
    {
        if ($collectionNames === []) {
            return false;
        }

        $success = 0;
        $client = static::getManagementClient();
        foreach ($collectionNames as $collectionName) {
            try {
                if ($client->collections[$collectionName]->exists()) {
                    $client->collections[$collectionName]->documents[(string) $recordId]->delete();
                    Logger::log("Delete record #{$recordId} from collection {$collectionName}", "INFO");
                    $success++;
                }
            } catch (\Exception $exception) {
                Logger::log($exception::class . ": failed to delete #{$recordId} from collection {$collectionName}: " . $exception->getMessage(), "NOTICE");
            }
        }

        return $success === count($collectionNames);
    }

}
