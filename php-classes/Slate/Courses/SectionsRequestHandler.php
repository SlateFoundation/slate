<?php

namespace Slate\Courses;

use DB;
use ActiveRecord;
use DuplicateKeyException;
use Tag;
use Emergence\People\Person;
use Emergence\People\User;
use Emergence\CMS\BlogPost;
use Emergence\CMS\BlogRequestHandler;
use Emergence\Locations\LocationsRequestHandler;
use Slate\Term;
use Slate\TermsRequestHandler;
use Slate\People\Student;

class SectionsRequestHandler extends \Slate\RecordsRequestHandler
{
    public static $recordClass = Section::class;
    public static $accountLevelBrowse = false;
    public static $browseOrder = ['Code' => 'ASC'];

    /**
     * Sections per page in the HTML directory (?limit=0 shows all)
     */
    public static $directoryPageSize = 100;

    /**
     * Show the HTML directory, when no `term` is given, for the current
     * term (`?term=` with an empty value shows every term)
     */
    public static $directoryDefaultsToCurrentTerm = true;


    public static function handleRecordsRequest($action = false)
    {
        switch ($action ?: $action = static::shiftPath()) {
            case '*teachers':
                return static::respond('teachers', [
                    'data' => Person::getAllByQuery(
                        'SELECT Teacher.* FROM (SELECT PersonID FROM `%s` WHERE Role = "Teacher") Participant JOIN `%s` Teacher ON Teacher.ID = Participant.PersonID',
                        [
                            SectionParticipant::$tableName
                            ,Person::$tableName
                        ]
                    )
                ]);
            default:
                return parent::handleRecordsRequest($action);
        }
    }

    /**
     * The HTML directory pages through one term at a time; the JSON/CSV API
     * keeps its own defaults (every term, no limit) so API clients see no
     * change.
     */
    public static function handleBrowseRequest($options = [], $conditions = [], $responseID = null, $responseData = [])
    {
        if (static::peekResponseMode() !== 'html') {
            return parent::handleBrowseRequest($options, $conditions, $responseID, $responseData);
        }

        // (a search, ?q=, keeps looking across every term)
        if (static::$directoryDefaultsToCurrentTerm && !array_key_exists('term', $_REQUEST) && ($_REQUEST['q'] ?? '') === '' && ($CurrentTerm = Term::getClosest())) {
            $_REQUEST['term'] = $_GET['term'] = $CurrentTerm->Handle;
        }

        if (!isset($_REQUEST['limit']) && static::$directoryPageSize > 0) {
            $options['limit'] = static::$directoryPageSize;
        }

        if (($_REQUEST['sort'] ?? '') === '') {
            // the template groups sections by department, then course: page in
            // that order so a page holds whole groups
            $sectionAlias = Section::getTableAlias();
            $options['order'] = implode(', ', [
                '(SELECT Department.Title FROM `'.Course::$tableName.'` Course JOIN `'.Department::$tableName.'` Department ON Department.ID = Course.DepartmentID WHERE Course.ID = '.$sectionAlias.'.CourseID) ASC',
                '(SELECT Course.Title FROM `'.Course::$tableName.'` Course WHERE Course.ID = '.$sectionAlias.'.CourseID) ASC',
                '`'.$sectionAlias.'`.`Code` ASC'
            ]);
        }

        return parent::handleBrowseRequest($options, $conditions, $responseID, $responseData);
    }

    public static function respond($responseID, $responseData = [], $responseMode = false)
    {
        // the directory shows teachers, student counts and related records
        // for every listed section: load them for the whole page at once
        if ($responseID === 'courseSections' && in_array(static::peekResponseMode($responseMode), ['html', 'print', 'pdf'], true) && isset($responseData['data']) && is_array($responseData['data'])) {
            $sections = array_values(array_filter($responseData['data'], fn ($Section) => $Section instanceof Section));

            Section::prefetchForListing($sections);
            Section::primeActiveStudentsCounts($sections);
        }

        return parent::respond($responseID, $responseData, $responseMode);
    }

    protected static function peekResponseMode($responseMode = false)
    {
        return is_string($responseMode) && $responseMode !== '' ? $responseMode : static::getResponseMode();
    }

    protected static function buildBrowseConditions(array $conditions = [], array &$filterObjects = [])
    {
        $conditions = parent::buildBrowseConditions($conditions, $filterObjects);

        if ($Term = static::getRequestedTerm()) {
            $conditions['TermID'] = [ 'values' => $Term->getRelatedTermIDs() ];
            $filterObjects['Term'] = $Term;
        }

        if ($Course = static::getRequestedCourse()) {
            $conditions['CourseID'] = $Course->ID;
            $filterObjects['Course'] = $Course;
        }

        if ($Location = static::getRequestedLocation()) {
            $conditions['LocationID'] = $Location->ID;
            $filterObjects['Location'] = $Location;
        }

        if ($Schedule = static::getRequestedSchedule()) {
            $conditions['ScheduleID'] = $Schedule->ID;
            $filterObjects['Schedule'] = $Schedule;
        }

        if ($Department = static::getRequestedDepartment()) {
            $courseIds = DB::allValues(
                'ID',
                'SELECT ID FROM `%s` WHERE DepartmentID = %u',
                [
                    Course::$tableName,
                    $Department->ID
                ]
            );

            $conditions[] = sprintf('CourseID IN (%s)', count($courseIds) > 0 ? implode(',', $courseIds) : '0');
            $filterObjects['Department'] = $Department;
        }

        if ($EnrolledUser = static::getRequestedStudent('enrolled_user')) {
            $enrolledSectionIds = DB::allValues(
                'CourseSectionID',
                'SELECT CourseSectionID FROM `%s` WHERE PersonID = %u',
                [
                    SectionParticipant::$tableName,
                    $EnrolledUser->ID
                ]
            );

            $conditions[] = sprintf('ID IN (%s)', count($enrolledSectionIds) > 0 ? implode(',', $enrolledSectionIds) : '0');
            $filterObjects['EnrolledUser'] = $EnrolledUser;
        }

        return $conditions;
    }

    public static function handleRecordRequest(ActiveRecord $Section, $action = false)
    {
        switch ($action ?: $action = static::shiftPath()) {
            case 'cohorts':
                return static::handleCohortsRequest($Section);
            case 'post':
                $GLOBALS['Session']->requireAuthentication();
                return BlogRequestHandler::handleCreateRequest(BlogPost::create([
                    'Class' => BlogPost::class,
                    'Context' => $Section
                ]));
            case 'students':
                return static::handleStudentsRequest($Section);
            case '':
            case false:
                return static::handleSectionRequest($Section, $action);
            default:
                return parent::handleRecordRequest($Section, $action);
        }
    }

    public static function handleSectionRequest(Section $Section, $action)
    {
        $className = static::$recordClass;

        $limit = isset($_REQUEST['limit']) && ctype_digit($_REQUEST['limit']) ? (int)$_REQUEST['limit'] : 10;
        $offset = isset($_REQUEST['offset']) && ctype_digit($_REQUEST['offset']) ? (int)$_REQUEST['offset'] : 0;
        $handle = $_REQUEST['blog-tag'];

        $conditions = [];
        $latestTeacherPost = false;
        $tag = null;

        if ($handle) {
            $tag = Tag::getByHandle($handle);

            if (!$tag) {
                return static::throwNotFoundError('tag not found');
            }
        } else {
            $latestTeacherPost = $Section->findLatestTeacherPost();

            if ($latestTeacherPost) {
                $conditions[] = sprintf('ID != %u', $latestTeacherPost->ID);
            }
        }

        $blogPosts = $Section->findBlogPosts($conditions, $limit ?: 4, $offset, $tag);
        $total = DB::foundRows();

        // load what each listed post renders for the whole list at once
        if (method_exists(BlogPost::class, 'prefetchForDisplay')) {
            BlogPost::prefetchForDisplay($latestTeacherPost ? array_merge([$latestTeacherPost], $blogPosts) : $blogPosts);
        }

        return static::respond(static::getTemplateName($className::$singularNoun), [
            'success' => true
            ,'data' => $Section
            ,'tags' => $Section->findBlogTags()
            ,'blogTag' => $tag
            ,'latestTeacherPost' => $latestTeacherPost
            ,'blogPosts' => $blogPosts
            ,'total' => $total
            ,'limit' => $limit
            ,'offset' => $offset
        ]);
    }

    public static function handleCohortsRequest(Section $Section)
    {
        return static::respond('sectionCohorts', [
            'success' => true,
            'data' => $Section->getCohorts()
        ]);
    }

    public static function handleStudentsRequest(Section $Section)
    {
        if (!$GLOBALS['Session']->hasAccountLevel('Staff')) {
            $userIsStudent = false;

            foreach ($Section->Students as $Student) {
                if ($Student->ID == $GLOBALS['Session']->PersonID) {
                    $userIsStudent = true;
                    break;
                }
            }

            if (!$userIsStudent) {
                return static::throwUnauthorizedError();
            }
        }

        // conditionally filter students by cohort
        if (!empty($_REQUEST['cohort'])) {
            try {
                $students = Person::getAllByQuery('
                    SELECT Person.* FROM `%1$s` Person
                    JOIN `%2$s` SectionParticipant ON Person.ID = SectionParticipant.PersonID
                    WHERE SectionParticipant.CourseSectionID = %3$u
                    AND SectionParticipant.Cohort = "%4$s"
                ', [
                    Person::$tableName, // 1
                    SectionParticipant::$tableName, // 2
                    $Section->ID, // 3
                    DB::escape($_REQUEST['cohort']) // 4
                ]);
            } catch (\TableNotFoundException) {
                $students = [];
            }
        } elseif (!empty($_REQUEST['inactive'])) {
            $students = $Section->Students;
        } else {
            $students = $Section->ActiveStudents;
        }

        return static::respond('students', [
            'data' => $students
        ]);
    }
}
