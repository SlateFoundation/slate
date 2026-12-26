<?php

namespace Slate\Courses;

use Cache;
use DB;
use HandleBehavior;
use DuplicateKeyException;
use TableNotFoundException;
use TagItem;
use Emergence\People\IPerson;
use Emergence\People\Person;
use Emergence\People\User;
use Emergence\Locations\Location;
use Emergence\Connectors\Mapping;
use Emergence\CMS\BlogPost;
use Slate\Term;
use Slate\Courses\SectionParticipant;

class Section extends \VersionedRecord
{
    use \Emergence\Connectors\LaunchableTrait;


    // VersionedRecord configuration
    public static $historyTable = 'history_course_sections';

    // ActiveRecord configuration
    public static $tableName = 'course_sections';

    // rows looked up by ID/handle are kept in the shared cache across
    // requests; any write to the table through this instance retires them
    public static $useCache = true;
    public static $singularNoun = 'course section';
    public static $pluralNoun = 'course sections';
    public static $collectionRoute = '/sections';

    // required for shared-table subclassing support
    public static $rootClass = self::class;
    public static $defaultClass = self::class;
    public static $subClasses = [self::class];

    public static $searchConditions = [
        'Code' => [
            'qualifiers' => ['any','code']
            ,'points' => 3
            ,'sql' => 'Code LIKE "%%%s%%"'
        ],
        'Title' => [
            'qualifiers' => ['any','title']
            ,'points' => 2
            ,'sql' => 'Title LIKE "%%%s%%"'
        ],
        'Teacher' => [
            'qualifiers' => ['teacher']
            ,'callback' => 'getTeacherSearchSql'
        ],
        'Course' => [
            'qualifiers' => ['course']
            ,'callback' => 'getCourseSearchSql'
        ],
        'Department' => [
            'qualifiers' => ['department']
            ,'callback' => 'getDepartmentSearchSql'
        ],
        'Term' => [
            'qualifiers' => ['term']
            ,'callback' => 'getTermSearchSql'
        ],
        'Schedule' => [
            'qualifiers' => ['schedule']
            ,'callback' => 'getScheduleSearchSql'
        ],
        'Location' => [
            'qualifiers' => ['location']
            ,'callback' => 'getLocationSearchSql'
        ]
    ];

    public static $fields = [
        'CourseID' => [
            'type' => 'integer'
            ,'unsigned' => true
            ,'index' => true
        ]
        ,'Title' => [
            'default' => null
        ]
        ,'Code' => [
            'unique' => true
        ]
        ,'Status' => [
            'type' => 'enum'
            ,'values' => ['Hidden','Live','Deleted']
            ,'default' => 'Live'
        ]
        ,'Notes' => [
            'type' => 'clob'
            ,'fulltext' => true
            ,'notnull' => false
        ]
        ,'StudentsCapacity' => [
            'type' => 'integer'
            ,'unsigned' => true
            ,'notnull' => false
        ]
        ,'TermID' => [
            'type' => 'integer'
            ,'unsigned' => true
            ,'notnull' => false
        ]
        ,'ScheduleID' => [
            'type' => 'integer'
            ,'unsigned' => true
            ,'notnull' => false
        ]
        ,'LocationID' => [
            'type' => 'integer'
            ,'unsigned' => true
            ,'notnull' => false
        ]
    ];

    public static $relationships = [
        'Course' => [
            'type' => 'one-one'
            ,'class' => Course::class
        ]
        ,'Term' => [
            'type' => 'one-one'
            ,'class' => Term::class
        ]
        ,'Schedule' => [
            'type' => 'one-one'
            ,'class' => Schedule::class
        ]
        ,'Location' => [
            'type' => 'one-one'
            ,'class' => Location::class
        ]
        ,'Participants' => [
            'type' => 'one-many'
            ,'class' => SectionParticipant::class
            ,'foreign' => 'CourseSectionID'
            ,'order' => 'Role DESC, (SELECT CONCAT(LastName,FirstName) FROM people WHERE people.id = PersonID)'
        ]
        ,'ActiveTeachers' => [
            'type' => 'many-many'
            ,'class' => Person::class
            ,'linkClass' => SectionParticipant::class
            ,'linkLocal' => 'CourseSectionID'
            ,'linkForeign' => 'PersonID'
            ,'conditions' => [
                'Link.Role = "Teacher"',
                '(Link.StartDate IS NULL OR DATE(Link.StartDate) <= CURRENT_DATE)',
                '(Link.EndDate IS NULL OR DATE(Link.EndDate) >= CURRENT_DATE)'
            ]
        ]
        ,'Teachers' => [
            'type' => 'many-many'
            ,'class' => Person::class
            ,'linkClass' => SectionParticipant::class
            ,'linkLocal' => 'CourseSectionID'
            ,'linkForeign' => 'PersonID'
            ,'conditions' => ['Link.Role = "Teacher"']
        ]
        ,'ActiveStudents' => [
            'type' => 'many-many'
            ,'class' => Person::class
            ,'linkClass' => SectionParticipant::class
            ,'linkLocal' => 'CourseSectionID'
            ,'linkForeign' => 'PersonID'
            ,'conditions' => [
                'Link.Role = "Student"',
                '(Link.StartDate IS NULL OR DATE(Link.StartDate) <= CURRENT_DATE)',
                '(Link.EndDate IS NULL OR DATE(Link.EndDate) >= CURRENT_DATE)'
            ]
        ]
        ,'Students' => [
            'type' => 'many-many'
            ,'class' => Person::class
            ,'linkClass' => SectionParticipant::class
            ,'linkLocal' => 'CourseSectionID'
            ,'linkForeign' => 'PersonID'
            ,'conditions' => ['Link.Role = "Student"']
        ]
        ,'Mappings' => [
            'type' => 'context-children'
            ,'class' => Mapping::class
            ,'contextClass' => self::class
        ]
        ,'BlogPosts' => [
            'type' => 'one-many'
            ,'class' => BlogPost::class
            ,'contextClass' => self::class
            ,'foreign' => 'ContextID'
        ]
      ];

    public static $validators = [
        'Course' => [
            'validator' => 'require-relationship'
            ,'errorMessage' => 'Course must be selected'
        ]
    ];

    public static $dynamicFields = [
        'Course'
        ,'Term'
        ,'Schedule'
        ,'Location'
        ,'Teachers'
        ,'StudentsCount' => [
            'method' => 'getStudentsCount'
        ]
    ];

    public static $sorters = [
        'CourseTitle' => [self::class, 'sortCourseTitle'],
        'CurrentTerm' => [self::class, 'sortCurrentTerm']
    ];


    public static function sortCourseTitle($dir, $name)
    {
        return '(SELECT Course.Title FROM courses Course WHERE Course.ID = CourseSection.CourseID) '.$dir;
    }

    public static function sortCurrentTerm($dir, $name)
    {
        $tableAlias = static::getTableAlias();
        $sortedTermIds = DB::allValues(
            'ID',
            'SELECT ID '.
            '  FROM `%s` Term'.
            ' ORDER BY IF('.
            '                Term.StartDate <= CURRENT_DATE AND Term.EndDate > CURRENT_DATE,'.
            '                2, '. // current = 2
            '                IF ('.
            '                       Term.EndDate >= CURRENT_DATE,'.
            '                       1,'. // upcoming = 1
            '                       0'.  // previous = 0
            '                   )'.
            '            ) DESC,'.
            '            ABS(DATEDIFF(Term.StartDate, CURRENT_DATE)) ASC,'.
            '            Term.Left DESC',
            [
                Term::$tableName
            ]
        );

        // ASC = current, future, past
        // DESC = past, future, current
        return 'FIELD('.$tableAlias.'.TermID, '.implode(', ', $sortedTermIds).') '.$dir;
    }

    public function save($deep = true)
    {
        // generate short code
        if (!$this->Code) {
            $this->Code = HandleBehavior::getUniqueHandle(static::class, $this->Course->Code, [
                'handleField' => 'Code'
                ,'suffixFormat' => '%s-%03u'
                ,'alwaysSuffix' => true
                ,'case' => 'upper'
            ]);
        }

        // call parent
        parent::save($deep);
    }

    /**
     * Computed titles this request, by section ID, with what they were
     * computed from
     */
    protected static $_computedTitles = [];

    public function getTitle()
    {
        if ($this->Title) {
            return $this->Title;
        }

        // the computed title costs a course, teachers and schedule lookup,
        // and a page can hold many instances of one section (one per blog
        // post in it): compute it once per section per request, again only
        // if its course or schedule changes or a table it reads is written
        $sectionId = $this->getValue('ID');
        $titleSource = [$this->getValue('CourseID'), $this->getValue('ScheduleID')];

        if (method_exists(DB::class, 'getWriteGeneration')) {
            foreach ([SectionParticipant::$tableName, Person::$tableName, Course::$tableName, Schedule::$tableName] as $table) {
                $titleSource[] = DB::getWriteGeneration($table);
            }
        }

        $cached = $sectionId !== null ? (static::$_computedTitles[$sectionId] ?? null) : null;

        if ($cached === null || $cached['source'] !== $titleSource) {
            $cached = [
                'source' => $titleSource,
                'title' => $this->buildTitle()
            ];

            if ($sectionId !== null) {
                static::$_computedTitles[$sectionId] = $cached;
            }
        }

        return $cached['title'];
    }

    protected function buildTitle()
    {
        // start with course title
        $title = $this->Course->Title;

        // append teachers list
        $teachers = $this->Teachers;

        if (count($teachers) > 0) {
            $adviseesByTeacher = static::getAdviseeCounts();

            usort(
                $teachers,
                function (IPerson $Teacher1, IPerson $Teacher2) use ($adviseesByTeacher): int {
                    $advisees1 = @$adviseesByTeacher[$Teacher1->ID];
                    $advisees2 = @$adviseesByTeacher[$Teacher2->ID];

                    if ($advisees1 == $advisees2) {
                        return strcasecmp(
                            "{$Teacher1->LastName}, {$Teacher1->FirstName}",
                            "{$Teacher2->LastName}, {$Teacher2->FirstName}"
                        );
                    }

                    return ($advisees1 > $advisees2) ? -1 : 1;
                }
            );

            $title .= "\xC2\xA0\xC2\xB7 ".implode(
                '/',
                array_map(
                    fn (IPerson $Teacher) => $Teacher->LastName,
                    $teachers
                )
            );
        }

        // append schedule
        if ($this->Schedule) {
            $title .= "\xC2\xA0\xC2\xB7 {$this->Schedule->Title}";
        }

        return $title;
    }

    /**
     * Current advisee count by advisor ID (orders teachers in computed
     * titles), kept for the request and, keyed to the people table's write
     * generation, in the shared cache for a few minutes
     *
     * @return array<int,int>
     */
    public static function getAdviseeCounts()
    {
        static $adviseesByTeacher = null;

        if ($adviseesByTeacher !== null) {
            return $adviseesByTeacher;
        }

        $cacheKey = method_exists(DB::class, 'getTableCacheGeneration')
            ? 'slate-sections/advisee-counts/'.date('Y').'/'.DB::getTableCacheGeneration(Person::$tableName)
            : null;

        if ($cacheKey !== null && is_array($cached = Cache::fetch($cacheKey))) {
            return $adviseesByTeacher = $cached;
        }

        $adviseesByTeacher = DB::valuesTable(
            'AdvisorID',
            'Advisees',
            'SELECT AdvisorID, COUNT(*) AS Advisees FROM people WHERE GraduationYear >= YEAR(CURRENT_DATE) - 1 GROUP BY AdvisorID'
        );

        if ($cacheKey !== null) {
            Cache::store($cacheKey, $adviseesByTeacher, 300);
        }

        return $adviseesByTeacher;
    }

    public function getHandle()
    {
        return $this->Code;
    }

    public static function getByHandle($handle)
    {
        return static::getByCode($handle);
    }

    public static function getByCode($code)
    {
        return static::getByField('Code', $code);
    }

    public static function assignCourses($personID, $courses, $role = 'Student')
    {
        $assignedCourses = [];

        foreach ($courses as $courseTitle) {
            if (!$courseTitle) {
                continue;
            }

            if ($Course = static::getFromHandle($courseTitle)) {
                $Course->assignParticipant($personID, $role);
                $assignedCourses[] = $Course;
            }
        }

        return $assignedCourses;
    }

    public function assignParticipant($personID, $role)
    {
        $participantData = [
            'CourseSectionID' => $this->ID
            ,'PersonID' => $personID
            ,'role' => $role
        ];

        try {
            return SectionParticipant::create($participantData, true);
        } catch (DuplicateKeyException) {
            return SectionParticipant::getByWhere($participantData);
        }
    }

    /**
     * Active-student count primed by primeActiveStudentsCounts()
     */
    protected $_activeStudentsCount;

    /**
     * Number of active students (the size of `ActiveStudents`) without
     * loading their records: from primeActiveStudentsCounts() when the
     * listing primed it, else one COUNT query
     */
    public function getActiveStudentsCount()
    {
        if ($this->_activeStudentsCount === null) {
            static::primeActiveStudentsCounts([$this]);
        }

        return $this->_activeStudentsCount;
    }

    /**
     * Count the active students of every section in a list with one grouped
     * query, counting exactly what `ActiveStudents` would load (current
     * student enrollments whose person exists)
     *
     * @param Section[] $sections
     */
    public static function primeActiveStudentsCounts(array $sections)
    {
        $sectionsById = [];
        foreach ($sections as $Section) {
            if ($Section instanceof self && ($sectionId = (int) $Section->getValue('ID')) > 0) {
                $sectionsById[$sectionId][] = $Section;
            }
        }

        if ($sectionsById === []) {
            return;
        }

        try {
            $counts = DB::valuesTable(
                'CourseSectionID',
                'StudentsCount',
                'SELECT Link.CourseSectionID, COUNT(*) AS StudentsCount'
                .'  FROM `%s` Link'
                .'  JOIN `%s` Related ON (Related.ID = Link.PersonID)'
                .' WHERE Link.CourseSectionID IN (%s)'
                .'   AND Link.Role = "Student"'
                .'   AND (Link.StartDate IS NULL OR DATE(Link.StartDate) <= CURRENT_DATE)'
                .'   AND (Link.EndDate IS NULL OR DATE(Link.EndDate) >= CURRENT_DATE)'
                .' GROUP BY Link.CourseSectionID',
                [
                    SectionParticipant::$tableName,
                    Person::$tableName,
                    implode(',', array_keys($sectionsById))
                ]
            );
        } catch (TableNotFoundException) {
            $counts = [];
        }

        foreach ($sectionsById as $sectionId => $sectionInstances) {
            foreach ($sectionInstances as $Section) {
                $Section->_activeStudentsCount = (int) ($counts[$sectionId] ?? 0);
            }
        }
    }

    /**
     * Load the `ActiveTeachers` of a list of sections in one query; each
     * section's own `ActiveTeachers` then reads them without a query (when
     * the framework offers ActiveRecord::prefetchRelated())
     *
     * @param Section[] $sections
     */
    public static function prefetchActiveTeachers(array $sections)
    {
        if (method_exists(static::class, 'prefetchRelated')) {
            static::prefetchRelated($sections, 'ActiveTeachers');
        }
    }

    /**
     * Load what a listing of sections renders (course and its department,
     * term, location, schedule, teachers) for the whole list at once, when
     * the framework offers ActiveRecord::prefetchRelated()
     *
     * @param Section[] $sections
     */
    public static function prefetchForListing(array $sections)
    {
        if (!method_exists(static::class, 'prefetchRelated')) {
            return;
        }

        static::prefetchTitles($sections);
        static::prefetchRelated($sections, 'Term', 'Location', 'ActiveTeachers');

        if (method_exists(Course::class, 'prefetchRelated')) {
            Course::prefetchRelated(array_values(array_filter(array_map(fn (Section $Section) => $Section->getValue('Course'), $sections), fn ($Course) => $Course instanceof Course)), 'Department');
        }
    }

    /**
     * Load what getTitle() reads (course, teachers, schedule) for a list of
     * sections at once, when the framework offers prefetchRelated()
     *
     * @param Section[] $sections
     */
    public static function prefetchTitles(array $sections)
    {
        if (method_exists(static::class, 'prefetchRelated')) {
            static::prefetchRelated($sections, 'Course', 'Schedule', 'Teachers');
        }
    }

    public function getStudentsCount()
    {
        try {
            return (int)DB::oneValue(
                'SELECT COUNT(*) FROM `%s` WHERE CourseSectionID = %u AND Role = "Student"',
                [
                    SectionParticipant::$tableName
                    ,$this->ID
                ]
            );
        } catch (TableNotFoundException) {
            return 0;
        }
    }

    public function getParticipant($person)
    {
        if ($person instanceof IPerson) {
            $person = $person->ID;
        }

        return SectionParticipant::getByWhere([
            'CourseSectionID' => $this->ID,
            'PersonID' => $person
        ]);
    }

    public function getCohorts()
    {
        try {
            return \DB::allValues('Cohort', '
                SELECT DISTINCT Cohort FROM `%s`
                WHERE CourseSectionID = %u
                AND Cohort IS NOT NULL
                ORDER BY Cohort
            ', [
                SectionParticipant::$tableName,
                $this->ID
            ]);
        } catch (\TableNotFoundException) {
            return [];
        }
    }

    public function findBlogTags()
    {
        return TagItem::getTagsSummary([
            'Class' => BlogPost::class,
            'classConditions' => [
                'ContextClass' => static::getStaticRootClass(),
                'ContextID' => $this->ID
            ]
        ]);
    }

    public function findBlogPosts($conditions, $limit, $offset, $tag)
    {
        $options = [
          'limit' => $limit,
          'offset' => $offset,
          'calcFoundRows' => 'yes',
          'conditions' => $conditions
        ];

        if ($tag != null) {

            $tagItemIDs = DB::allValues(
                'ContextID',
                'SELECT ContextID FROM `tag_items` WHERE (`ContextClass` = "%s") AND (`TagID` = %u)',
                [
                    DB::escape(BlogPost::getStaticRootClass()),
                    $tag->ID
                ]
            );

            $options = array_merge_recursive($options, [
                'conditions' => [
                    'ID' => [
                        'operator' => 'IN',
                        'values' => count($tagItemIDs) > 0 ? $tagItemIDs : '0'
                    ]
                ]
            ]);
        }

        return BlogPost::getAllPublishedByContextObject($this, $options);
    }

    public function findLatestTeacherPost()
    {
        $sectionTeacherIds = array_map(fn ($Teacher) => $Teacher->ID, $this->ActiveTeachers);

        $latestTeacherPost = BlogPost::getAllPublishedByContextObject($this, array_merge_recursive([
            'conditions' => [
                'AuthorID' => [
                    'operator' => 'IN',
                    'values' => $sectionTeacherIds
                ]
            ],
            'limit' => 1
        ]));

        return count($latestTeacherPost) > 0 ? $latestTeacherPost[0] : null;
    }

    // search SQL generators
    protected static function getTeacherSearchSql($term, $condition)
    {
        $Teacher = User::getByUsername($term);

        if (!$Teacher) {
            return 'FALSE';
        }

        try {
            $sectionIds = DB::allValues(
                'CourseSectionID',
                'SELECT CourseSectionID FROM `%s` Participant WHERE Participant.PersonID = %u AND Role = "Teacher"',
                [
                    SectionParticipant::$tableName
                    ,$Teacher->ID
                ]
            );
        } catch (TableNotFoundException) {
            return 'FALSE';
        }

        if (count($sectionIds) === 0) {
            return 'FALSE';
        }

        return 'ID IN ('.implode(',', $sectionIds).')';
    }

    protected static function getCourseSearchSql($term, $condition)
    {
        $Course = Course::getByCode($term);

        return $Course ? "CourseID = $Course->ID" : 'FALSE';
    }

    protected static function getDepartmentSearchSql($term, $condition)
    {
        $Department = Department::getByHandle($term);

        if (!$Department) {
            return 'FALSE';
        }

        $courseIds = DB::allValues(
            'ID',
            'SELECT ID FROM `%s` Course WHERE Course.DepartmentID = %u',
            [
                Course::$tableName
                ,$Department->ID
            ]
        );

        if (count($courseIds) === 0) {
            return 'FALSE';
        }

        return 'CourseID IN ('.implode(',', $courseIds).')';
    }

    protected static function getTermSearchSql($term, $condition)
    {
        $Term = Term::getByHandle($term);

        if ($Term) {
            return 'TermID IN ('.implode(',', $Term->getRelatedTermIds()).')';
        }

        return 'FALSE';
    }

    protected static function getScheduleSearchSql($term, $condition)
    {
        $Schedule = Schedule::getByHandle($term);

        return $Schedule ? "ScheduleID = $Schedule->ID" : 'FALSE';
    }

    protected static function getLocationSearchSql($term, $condition)
    {
        $Location = Location::getByHandle($term);

        return $Location ? "LocationID = $Location->ID" : 'FALSE';
    }
}
