<?php

namespace Slate;

use Cache;
use DB;
use HandleBehavior;
use NestingBehavior;

class Term extends \VersionedRecord
{
    // number of days reporting period lasts after end of a term
    public static $reportingPeriod = 14;

    // NestingBehavior configuration
    public static $siblingOrder = 'StartDate, EndDate DESC';

    // VersionedRecord configuration
    public static $historyTable = 'history_terms';

    // ActiveRecord configuration
    public static $tableName = 'terms';

    // rows looked up by ID/handle are kept in the shared cache across
    // requests; any write to the table through this instance retires them
    public static $useCache = true;
    public static $singularNoun = 'term';
    public static $pluralNoun = 'terms';
    public static $collectionRoute = '/terms';

    // required for shared-table subclassing support
    public static $rootClass = self::class;
    public static $defaultClass = self::class;
    public static $subClasses = [self::class];

    public static $fields = [
        'Title' => [
            'fulltext' => true
            ,'notnull' => false
            ,'includeInSummary' => true
        ]
        ,'Handle' => [
            'unique' => true
            ,'notnull' => false
            ,'includeInSummary' => true
        ]

        ,'Status' => [
            'type' => 'enum'
            ,'values' => ['Hidden','Live','Deleted']
            ,'default' => 'Live'
        ]
        ,'StartDate' => [
            'type' => 'date'
            ,'notnull' => false
        ]
        ,'EndDate' => [
            'type' => 'date'
            ,'notnull' => false
        ]

        ,'ParentID' => [
            'type' => 'integer'
            ,'unsigned' => true
            ,'notnull' => false
        ]
        ,'Left' => [
            'type' => 'integer'
            ,'unsigned' => true
            ,'unique' => true
            ,'notnull' => false
        ]
        ,'Right' => [
            'type' => 'integer'
            ,'unsigned' => true
            ,'notnull' => false
        ]
    ];

    public static $relationships = [
        'Parent' => [
            'type' => 'one-one'
            ,'class' => self::class
        ]
    ];

    public static $searchConditions = [
        'Title' => [
            'qualifiers' => ['any','title']
            ,'points' => 2
            ,'sql' => 'Title LIKE "%%%s%%"'
        ]
        ,'Handle' => [
            'qualifiers' => ['any','handle']
            ,'points' => 2
            ,'sql' => 'Handle LIKE "%%%s%%"'
        ]
    ];

    public static function getClosest()
    {
        // asked several times per request (the sections directory, term
        // filters): look it up once, again only after a write to terms
        static $closest = null;
        $generation = method_exists(DB::class, 'getWriteGeneration') ? DB::getWriteGeneration(static::$tableName) : null;

        if ($closest !== null && $generation !== null && $closest['generation'] === $generation && $closest['date'] === date('Y-m-d')) {
            return $closest['term'];
        }

        $Term = static::findClosest();

        if ($generation !== null) {
            $closest = ['generation' => $generation, 'date' => date('Y-m-d'), 'term' => $Term];
        }

        return $Term;
    }

    protected static function findClosest()
    {
        if ($Term = static::getCurrent()) {
            return $Term;
        }

        if ($Term = static::getNext()) {
            return $Term;
        }

        if ($Term = static::getPrevious()) {
            return $Term;
        }

        return null;
    }

    public static function getCurrent()
    {
        return static::getByWhere('CURRENT_DATE BETWEEN StartDate AND EndDate', ['order' => '`Right` - `Left`']);
    }

    public static function getForDate($date)
    {
        if (is_string($date)) {
            $date = strtotime($date);
        }

        return static::getByWhere(
            sprintf('FROM_UNIXTIME(%u) BETWEEN StartDate AND EndDate', $date),
            [
                'order' => '`Right` - `Left`'
            ]
        );
    }

    public static function getCurrentReporting()
    {
        $Term = static::getCurrent();

        if ((time() - strtotime((string) $Term->StartDate)) / (60 * 60 * 24) <= static::$reportingPeriod) {
            return $Term->getPreviousSibling();
        }

        return $Term;
    }

    public static function getLastTerm()
    {
        return static::getByWhere('Status = "Live"', ['order' => 'EndDate DESC, `Right` - `Left`']);
    }

    public static function getPrevious()
    {
        return static::getByWhere('Status = "Live" AND EndDate < CURRENT_TIMESTAMP', ['order' => 'EndDate DESC, `Right` - `Left`']);
    }

    public static function getNext()
    {
        return static::getByWhere('Status = "Live" AND StartDate > CURRENT_TIMESTAMP', ['order' => 'StartDate ASC, `Right` - `Left`']);
    }

    public static function getAllMaster()
    {
        return static::getAllByWhere('ParentID IS NULL', ['order' => 'StartDate DESC']);
    }

    public static function getOrCreateByHandle($handle, $save = false)
    {
        if ($Term = static::getByHandle($handle)) {
            return $Term;
        }
        return static::create([
            'Title' => $handle
            ,'Handle' => $handle
        ], $save);
    }

    public static function getOrCreateByTitle($title, $save = false)
    {
        if ($Term = static::getByField('Title', $title)) {
            return $Term;
        }
        return static::create([
            'Title' => $title
        ], $save);
    }

    public static function getClosestGraduationYear()
    {
        if (!$Term = static::getClosest()) {
            return null;
        }

        return $Term->getGraduationYear();
    }

    /**
     * Seconds the "closest term" ID lists stay cached. Which term is closest
     * moves with the calendar, so the keys are also scoped to the day.
     */
    public static $closestCacheTtl = 3600;

    protected static function getClosestCacheKey($name)
    {
        return 'slate-terms/'.$name.'/'.date('Y-m-d');
    }

    public static function getClosestConcurrentTermIDs($forceRefresh = false)
    {
        $cacheKey = static::getClosestCacheKey('closest-concurrent-ids');

        if (!$forceRefresh && false !== ($termIds = Cache::fetch($cacheKey))) {
            return $termIds;
        }

        try {
            $termIds = static::getClosest()->getConcurrentTermIDs();
        } catch (\TableNotFoundException) {
            $termIds = [];
        }

        Cache::store($cacheKey, $termIds, static::$closestCacheTtl);

        return $termIds;
    }

    public static function getClosestMasterContainedTermIDs($forceRefresh = false)
    {
        $cacheKey = static::getClosestCacheKey('closest-master-contained-ids');

        if (!$forceRefresh && false !== ($termIds = Cache::fetch($cacheKey))) {
            return $termIds;
        }

        try {
            $termIds = static::getClosest()->getMaster()->getContainedTermIDs();
        } catch (\TableNotFoundException) {
            $termIds = [];
        }

        Cache::store($cacheKey, $termIds, static::$closestCacheTtl);

        return $termIds;
    }

    public function validate($deep = true)
    {
        // call parent
        parent::validate();

        $this->_validator->validate([
            'field' => 'Title'
            ,'errorMessage' => 'A title is required'
            ,'required' => false
        ]);

        // implement handles
        HandleBehavior::onValidate($this, $this->_validator);

        // save results
        return $this->finishValidation();
    }

    public function save($deep = true)
    {
        // implement handles
        HandleBehavior::onSave($this);

        // implement nesting
        NestingBehavior::onSave($this);

        // call parent
        parent::save($deep);

        // clear cache
        Cache::delete(static::getClosestCacheKey('closest-master-contained-ids'));
        Cache::delete(static::getClosestCacheKey('closest-concurrent-ids'));
    }

    public function getStartTimestamp()
    {
        return $this->StartDate ? strtotime($this->StartDate) : null;
    }

    public function getEndTimestamp()
    {
        if (!$this->EndDate) {
            return null;
        }

        $time = strtotime($this->EndDate);

        // treat "empty" time component as end of day
        if (date('H:i:s', $time) === '00:00:00') {
            $time += 60 * 60 * 24 - 1;
        }

        return $time;
    }

    public function getConcurrentTermIDs()
    {
        return DB::allValues(
            'ID',
            'SELECT ID FROM `%s` Term WHERE Term.Left <= %u AND Term.Right >= %u ORDER BY Term.Left DESC',
            [static::$tableName, $this->Left, $this->Right]
        );
    }

    public function getContainedTermIDs()
    {
        return DB::allValues(
            'ID',
            'SELECT ID FROM `%s` Term WHERE Term.Left >= %u AND Term.Right <= %u ORDER BY Term.Left DESC',
            [static::$tableName, $this->Left, $this->Right]
        );
    }

    public function getRelatedTermIDs()
    {
        return DB::allValues(
            'ID',
            'SELECT ID FROM `%1$s` Term WHERE (Term.Left >= %2$u AND Term.Right <= %3$u) OR (Term.Left <= %2$u AND Term.Right >= %3$u) ORDER BY Term.Left DESC',
            [static::$tableName, $this->Left, $this->Right]
        );
    }

    public function getMaster()
    {
        return static::getByQuery(
            'SELECT * FROM `%s` Term WHERE Term.Left <= %u AND Term.Right >= %u ORDER BY Term.Left ASC LIMIT 1',
            [static::$tableName, $this->Left, $this->Right]
        );
    }

    public function getPreviousSibling()
    {
        return static::getByQuery(
            'SELECT * FROM `%s` Term WHERE Term.Right < %u AND Term.Right - Term.Left = %u ORDER BY Term.Right DESC LIMIT 1',
            [static::$tableName, $this->Left, $this->Right - $this->Left]
        );
    }

    public function getNextSibling()
    {
        return static::getByQuery(
            'SELECT * FROM `%s` Term WHERE Term.Left > %u AND Term.Right - Term.Left = %u ORDER BY Term.Left ASC LIMIT 1',
            [static::$tableName, $this->Right, $this->Right - $this->Left]
        );
    }

    public function getFuzzyTitle()
    {
        // TODO: figure out what this is used for and update to use new q/s/y prefix scheme
        $regexTermArray = [
            '/(\d{4}-\d{2}): (\d{1,}\w{2} Quarter)/' => 'Quarter'
            ,'/(\d{4}-\d{2})\.S(\d{1})/' => 'Semester'
            ,'/(\d{4}-\d{2})/' => 'School Year'
        ];

        foreach ($regexTermArray as $regex => $term) {
            preg_match($regex, $this->Title, $matches);

            if ($matches !== []) {
                $fuzzyTitle = $matches[1];

                if ($term === 'Quarter') {
                    $fuzzyTitle .= ' '.$matches[2];
                } elseif ($term === 'Semester') {
                    $semester = $matches[2] == 1 ? '1st' : '2nd' ;
                    $fuzzyTitle .=  ' '.$semester.' Semester';
                }

                return $fuzzyTitle;
            }
        }
        return null;
    }

    public function getGraduationYear()
    {
        return (int)substr((string) $this->getMaster()->EndDate, 0, 4);
    }
}
