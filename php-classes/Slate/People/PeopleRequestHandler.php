<?php

namespace Slate\People;

use ActiveRecord;
use Emergence\People\Person;
use Emergence\CMS\BlogPost;
use Emergence\People\GuardianRelationship;
use Emergence\People\Groups\Group;
use Slate\Term;
use Slate\TermsRequestHandler;
use Slate\RecordsRequestHandler as SlateRecordsRequestHandler;
use Slate\Courses\Section;
use Slate\Courses\SectionParticipant;
use Slate\People\AccountLock\AccountLockRequestHandler;
use Slate\People\Merge\MergeRequestHandler;

class PeopleRequestHandler extends \PeopleRequestHandler
{
    public static $userResponseModes = [
        'application/json' => 'json'
        ,'text/csv' => 'csv'
        ,'application/pdf' => 'pdf'
        ,'text/html; display=print' => 'print'
    ];
    public static $accountLevelBrowse = 'User';

    /**
     * Most recent posts shown on a person's profile page; the rest are
     * linked (the blog index filtered to the author)
     */
    public static $profileBlogPostsLimit = 10;

    public static function handleRecordsRequest($action = false)
    {
        switch ($action ?: $action = static::shiftPath()) {
            case '*advisors':
                $GLOBALS['Session']->requireAuthentication();

                return static::respond('advisors', [
                    'data' => Student::getDistinctAdvisors()
                ]);
            case '*graduation-years':
                $GLOBALS['Session']->requireAuthentication();

                return static::respond('graduation-years', [
                    'data' => Student::getDistinctGraduationYears()
                ]);
            case '*students':
                return static::handleStudentsRequest();
            case '*student-lists':
                return static::handleStudentListsRequest();
            case 'merge':
                // note: no leading '*' -- unlike the other collection-level
                // keywords here, the path is a literal contract in
                // specs/api/person-merge.md (`/people/merge/...`)
                return MergeRequestHandler::handleRequest();
            default:
                return parent::handleRecordsRequest($action);
        }
    }

    public static function handleBrowseRequest($options = [], $conditions = [], $responseID = null, $responseData = [])
    {
        global $Session;

        $Session->requireAuthentication();

        if (!$Session->hasAccountLevel('Staff')) {
            $accessibleIds = array_merge(
                GuardianRelationship::getWardIds($Session->Person),
                [ $Session->PersonID ]
            );

            $conditions[] = 'ID IN ('.implode(',', $accessibleIds).')';
        }

        return parent::handleBrowseRequest($options, $conditions, $responseID, $responseData);
    }

    public static function handleStudentsRequest()
    {
        $conditions = [
            'Class' => Student::class
        ];

        if (is_array($students = SlateRecordsRequestHandler::getRequestedStudents('list'))) {
            $conditions['ID'] = [
                'values' => array_map(fn ($Student) => $Student->ID, $students)
            ];
        }

        return static::handleBrowseRequest([], array_values(Student::mapConditions($conditions)));
    }

    public static function handleStudentListsRequest()
    {
        $GLOBALS['Session']->requireAuthentication();

        $lists = [];


        // compile sections for current user, current term, or selected term
        if (
            $GLOBALS['Session']->Person
            && count($GLOBALS['Session']->Person->CurrentCourseSections)
            && (
                empty($_GET['sections']) ||
                $_GET['sections'] != 'all'
            )
        ) {
            foreach ($GLOBALS['Session']->Person->CurrentCourseSections as $Section) {
                $lists[] = [
                    'groupId' => 'sections',
                    'groupLabel' => 'My Sections',
                    'label' => $Section->getTitle(),
                    'code' => $Section->Code,
                    'value' => "section:{$Section->Code}"
                ];

                foreach ($Section->getCohorts() as $cohort) {
                    $lists[] = [
                        'groupId' => 'sections',
                        'groupLabel' => 'My Sections',
                        'label' => "{$Section->getTitle()} ▸ {$cohort}",
                        'code' => $Section->Code,
                        'value' => "section:{$Section->Code}:{$cohort}"
                    ];
                }
            }
        } else {
            if (empty($_GET['term'])) {
                if (!$Term = Term::getClosest()) {
                    return static::throwInvalidRequestError('no current term found');
                }
            } elseif (!$Term = TermsRequestHandler::getRecordByHandle($_GET['term'])) {
                return static::throwNotFoundError('requested term not found');
            }

            $sections = Section::getAllByWhere([
                'TermID' => [
                    'values' => $Term->getRelatedTermIDs()
                ]
            ]);

            foreach ($sections as $Section) {
                $lists[] = [
                    'groupId' => 'sections',
                    'groupLabel' => "All sections in {$Term->Title}",
                    'label' => $Section->getTitle(),
                    'code' => $Section->Code,
                    'value' => "section:{$Section->Code}"
                ];

                foreach ($Section->getCohorts() as $cohort) {
                    $lists[] = [
                        'groupId' => 'sections',
                        'groupLabel' => "All sections in {$Term->Title}",
                        'label' => "{$Section->getTitle()} ▸ {$cohort}",
                        'code' => $Section->Code,
                        'value' => "section:{$Section->Code}:{$cohort}"
                    ];
                }
            }
        }


        // compile user groups
        foreach (Group::getAll(['order' => ['Left' => 'ASC']]) as $Group) {
            $lists[] = [
                'groupId' => 'groups',
                'groupLabel' => 'User Groups',
                'label' => $Group->getFullPath(' ▸ '),
                'value' => "group:{$Group->Handle}"
            ];
        }


        // build options
        $groupOptions = [];

        if (!isset($Term)) {
            $groupOptions['sections'] = [
                [
                    'label' => 'Show all sections',
                    'query' => [
                        'sections' => 'all'
                    ]
                ]
            ];
        } else {
            $groupOptions['sections'] = [
                [
                    'label' => 'Show only my sections',
                    'query' => [
                        'sections' => 'enrolled'
                    ]
                ]
            ];
        }


        return static::respond('studentLists', [
            'data' => $lists,
            'groupOptions' => $groupOptions
        ]);
    }

    public static function handleRecordRequest(ActiveRecord $Person, $action = false)
    {
        switch ($action ?: $action = static::shiftPath()) {
            case 'courses':
                return static::handleCoursesRequest($Person);
            case 'lock':
            case 'unlock':
                return AccountLockRequestHandler::handlePersonRequest($Person, (string) $action);
            default:
                return parent::handleRecordRequest($Person, $action);
        }
    }

    /**
     * The person's most recent published posts for their profile page, with
     * what each renders loaded up front
     *
     * @return array{posts: BlogPost[], more: bool, moreUrl: string}
     */
    public static function getProfileBlogPosts(Person $Person)
    {
        $limit = static::$profileBlogPostsLimit;

        // one past the limit tells whether there are more, without a COUNT
        $posts = BlogPost::getAllPublishedByAuthor($Person, $limit ? ['limit' => $limit + 1] : []);
        $more = $limit && count($posts) > $limit;

        if ($more) {
            $posts = array_slice($posts, 0, $limit);
        }

        BlogPost::prefetchForDisplay($posts);

        return [
            'posts' => $posts,
            'more' => $more,
            'moreUrl' => '/blog?'.http_build_query(['AuthorID' => $Person->getValue('ID')])
        ];
    }

    public static function handleCoursesRequest(Person $Person)
    {
        $GLOBALS['Session']->requireAccountLevel('Staff');

        $Term = empty($_REQUEST['termID']) ? Term::getClosest() : Term::getByID($_REQUEST['termID']);

        if (!$Term) {
            return static::throwNotFoundError('Term not found');
        }

        return static::respond('sections', [
            'data' => Section::getAllByQuery(
                'SELECT sections.* FROM `%s` participants INNER JOIN `%s` sections ON (participants.CourseSectionID = sections.ID) WHERE sections.Status = "Live" AND participants.PersonID = %u AND sections.TermID IN (%s)',
                [
                    SectionParticipant::$tableName
                    ,Section::$tableName
                    ,$Person->ID
                    ,implode(',', $Term->getRelatedTermIDs())
                ]
            )
        ]);
    }
}
