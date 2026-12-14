<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Logger;
use App\Core\Request;
use App\Core\Response;
use App\Core\View;
use App\Services\AdminCourseContent;
use App\Services\AdminCourses;
use App\Services\Announcements;
use App\Services\Assignments;
use App\Services\Auth;
use App\Services\CourseCards;
use App\Services\CourseCatalog;
use App\Services\CoursePricing;
use App\Services\OrderService;
use App\Services\LearningRules;
use App\Services\Questions;
use App\Services\Reviews;
use App\Services\Seo;
use App\Services\StudentLearning;
use App\Services\Study;
use App\Services\YouTube;
use Throwable;

/**
 * Public course catalogue, course details and the free-lesson player.
 *
 * Nothing here requires a session. Paid lesson bodies and files are excluded
 * by AdminCourseContent::publicTree() before the templates see them; the media
 * endpoints repeat their own server-side checks.
 */
final class CourseController extends Controller
{
    public function index(): Response
    {
        $filters = $this->catalogFilters();

        try {
            $result = AdminCourses::publicPaginate($filters);
        } catch (Throwable $exception) {
            Logger::error('courses.index_failed', ['message' => $exception->getMessage()]);

            return $this->catalogView($filters, [], $this->emptyPagination(), $this->catalogQuery($filters, 1), true, 500);
        }

        if (($result['ok'] ?? false) !== true) {
            return $this->catalogView($filters, [], $this->emptyPagination(), $this->catalogQuery($filters, 1), true, 500);
        }

        $pagination = $this->pagination($result);
        $query      = $this->catalogQuery($filters, $pagination['page']);

        return $this->catalogView(
            $filters,
            $this->catalogItems((array) ($result['items'] ?? [])),
            $pagination,
            $query,
            false
        );
    }

    /**
     * JSON feed for in-page search, level filtering and pagination. The HTML
     * fragment is rendered on the server so every visible string remains
     * translated and escaped by PHP.
     */
    public function data(): Response
    {
        try {
            $filters = $this->catalogFilters();
            $result  = AdminCourses::publicPaginate($filters);

            if (($result['ok'] ?? false) !== true) {
                return $this->jsonError('server_error', __('course_catalog.error_lead'), 500);
            }

            $pagination = $this->pagination($result);
            $query      = $this->catalogQuery($filters, $pagination['page']);
            $items      = $this->catalogItems((array) ($result['items'] ?? []));
            $html       = View::render('courses._catalog_grid', [
                'items'      => $items,
                'pagination' => $pagination,
                'query'      => $query,
                'summary'    => $this->catalogSummary($pagination),
                'loadError'  => false,
            ]);

            return $this->json([
                'ok'   => true,
                'data' => [
                    'html'       => $html,
                    'items'      => $items,
                    'pagination' => $pagination,
                    'query'      => $query,
                ],
            ])->withHeader('Cache-Control', 'no-store, private')
              ->withHeader('X-Robots-Tag', 'noindex, nofollow');
        } catch (Throwable $exception) {
            Logger::error('courses.data_failed', ['message' => $exception->getMessage()]);

            return $this->jsonError('server_error', __('course_catalog.error_lead'), 500);
        }
    }

    /** @param array<string, string> $params */
    public function show(array $params): Response
    {
        $slug = (string) ($params['slug'] ?? '');

        if (preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*$/', $slug) !== 1) {
            return $this->abort(404, 'errors.404');
        }

        $lessonQuery = Request::query('lesson', '');
        $lessonId = is_string($lessonQuery) && preg_match('/^\d{1,10}$/', $lessonQuery) === 1
            ? (int) $lessonQuery
            : null;

        try {
            $result = AdminCourseContent::publicTree($slug, $lessonId, (int) (Auth::id() ?? 0));
        } catch (Throwable $exception) {
            Logger::error('courses.show_failed', [
                'slug'    => $slug,
                'message' => $exception->getMessage(),
            ]);

            return $this->privateResponse($this->abort(500, 'errors.500'));
        }

        if (($result['ok'] ?? false) !== true) {
            $canonical = $lessonId !== null
                ? AdminCourseContent::publishedSlugForLesson($lessonId)
                : null;

            if ($canonical !== null && $canonical !== $slug) {
                return $this->redirect(
                    url('courses/' . $canonical) . '?lesson=' . $lessonId,
                    301
                );
            }

            return $this->abort(404, 'errors.404');
        }

        $course = (array) $result['course'];
        $view   = $this->courseView($course);

        try {
            CourseCatalog::trackView((int) $view['id']);
        } catch (Throwable $exception) {
            Logger::error('courses.view_track_failed', [
                'course_id' => (int) $view['id'],
                'message'   => $exception->getMessage(),
            ]);
        }

        $sections = [];
        $selected = null;

        foreach ((array) $result['sections'] as $section) {
            $sectionView = [
                'id'      => (int) $section['id'],
                'title'   => (string) ($section['title_ar'] ?? ''),
                'summary' => (string) ($section['summary_ar'] ?? ''),
                'lessons' => [],
            ];

            foreach ((array) $section['lessons'] as $lesson) {
                $lessonView = $this->lessonView($lesson, $slug);
                $sectionView['lessons'][] = $lessonView;

                if ($result['selected'] !== null && (int) $result['selected']['id'] === (int) $lesson['id']) {
                    $selected = $lessonView;
                }
            }

            $sections[] = $sectionView;
        }

        $related = [];

        try {
            $related = CourseCards::map(CourseCatalog::related((int) $view['id'], 3));
        } catch (Throwable $exception) {
            Logger::error('courses.related_failed', [
                'course_id' => (int) $view['id'],
                'message'   => $exception->getMessage(),
            ]);
        }

        $student = $this->studentState((int) $view['id'], (string) $view['slug']);
        $userId  = (int) ($student['user_id'] ?? 0);
        $user    = Auth::user();

        $reviewPage    = max(1, (int) Request::query('reviews_page', '1'));
        $questionPage  = max(1, (int) Request::query('qa_page', '1'));
        $questionQuery = Request::query('qa_q', '');
        $questionQuery = is_string($questionQuery) ? $questionQuery : '';

        $reviewData    = Reviews::pageForCourse((int) $view['id'], $reviewPage);
        $reviewSummary = Reviews::summary((int) $view['id']);
        $ownReview     = $userId > 0 ? Reviews::own($userId, (int) $view['id']) : null;

        $questionData = Questions::pageForCourse(
            (int) $view['id'],
            $questionPage,
            $questionQuery,
            $userId
        );

        $canManage     = $user !== null && Announcements::canManage((int) $view['id'], $user);
        $announcements = ($student['enrolled'] || $canManage)
            ? Announcements::forCourse((int) $view['id'], false, 20)
            : [];

        $seo = $this->seo(
            $view['title'],
            $view['summary'] !== '' ? $view['summary'] : $view['description'],
            'index,follow'
        );
        $seo['image']      = $view['cover_url'];
        $seo['type']       = 'website';
        $seo = Seo::applyCourse($seo, (int) $view['id']);
        $seo['jsonld'] = [
            Seo::breadcrumbSchema([
                ['name' => Seo::brand(), 'url' => base_url() . '/' . locale()],
                ['name' => (string) __('course_catalog.title'), 'url' => url('courses')],
                ['name' => (string) $view['title'], 'url' => url('courses/' . (string) $view['slug'])],
            ]),
        ];

        return $this->publicResponse($this->view('courses.show', [
            'seo'        => $seo,
            'course'     => $view,
            'sections'   => $sections,
            'selected'   => $selected,
            'lessonMissing' => (bool) ($result['lesson_missing'] ?? false),
            'schema'     => $this->courseSchema($view),
            'student'    => $student,
            'related'    => $related,
            'reviews'    => (array) ($reviewData['items'] ?? []),
            'reviewPagination' => (array) ($reviewData['pagination'] ?? []),
            'reviewSummary'    => $reviewSummary,
            'ownReview'        => $ownReview,
            'canReview'        => $userId > 0 && Reviews::canReview($userId, (int) $view['id']),
            'canReplyReviews'  => $user !== null && Reviews::canReply((array) $user, (int) $view['id']),
            'questions'        => (array) ($questionData['items'] ?? []),
            'questionPagination' => (array) ($questionData['pagination'] ?? []),
            'questionQuery'      => $questionQuery,
            'canAsk'             => $userId > 0 && Questions::canAsk($userId, (int) $view['id']),
            'canAnswer'          => $user !== null && Questions::canAnswer((int) $view['id'], $user),
            'announcements'      => $announcements,
            'canManageCourse'    => $canManage,
            'bodyClass'  => 'page-course',
        ]));
    }

    /** @param array<string, string> $params */
    public function lesson(array $params): Response
    {
        $slug = (string) ($params['slug'] ?? '');
        $rawId = (string) ($params['id'] ?? '');

        if (preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*$/', $slug) !== 1
            || preg_match('/^\d{1,10}$/', $rawId) !== 1
        ) {
            return $this->abort(404, 'errors.404');
        }

        $lessonId = (int) $rawId;

        try {
            $result = AdminCourseContent::publicTree($slug, $lessonId, (int) (Auth::id() ?? 0));
        } catch (Throwable $exception) {
            Logger::error('courses.lesson_failed', [
                'slug'    => $slug,
                'lesson'  => $lessonId,
                'message' => $exception->getMessage(),
            ]);

            return $this->privateResponse($this->abort(500, 'errors.500'));
        }

        if (($result['ok'] ?? false) !== true || $result['selected'] === null) {
            $canonical = AdminCourseContent::publishedSlugForLesson($lessonId);

            if ($canonical !== null && $canonical !== $slug) {
                return $this->redirect(
                    url('courses/' . $canonical . '/lesson/' . $lessonId),
                    301
                );
            }

            return $this->abort(404, 'errors.404');
        }

        $selected = (array) $result['selected'];
        $course   = (array) $result['course'];

        // A paid lesson never reaches the player. The course page explains the
        // subscription requirement.
        if ((bool) ($selected['locked'] ?? false)) {
            return $this->redirect(url('courses/' . $slug) . '?lesson=' . $lessonId);
        }

        $view     = $this->courseView($course);
        $lesson   = $this->lessonView($selected, $slug);
        $sections = (array) $result['sections'];

        $available = [];
        $sectionTitle = '';

        foreach ($sections as $section) {
            foreach ((array) $section['lessons'] as $item) {
                if ((bool) ($item['locked'] ?? false)) {
                    continue;
                }

                $available[] = $item;

                if ((int) $item['id'] === $lessonId) {
                    $sectionTitle = (string) ($section['title_ar'] ?? '');
                }
            }
        }

        $index = null;
        foreach ($available as $position => $item) {
            if ((int) $item['id'] === $lessonId) {
                $index = $position;
                break;
            }
        }

        $previous = null;
        $next     = null;

        if ($index !== null) {
            if (isset($available[$index - 1])) {
                $previous = $this->lessonView($available[$index - 1], $slug);
            }
            if (isset($available[$index + 1])) {
                $next = $this->lessonView($available[$index + 1], $slug);
            }
        }

        $media = $this->lessonMedia($lesson);

        $student = $this->studentState((int) $view['id'], (string) $view['slug']);

        if ($student['enrolled'] && isset($student['user_id'])) {
            $userId = (int) $student['user_id'];

            try {
                StudentLearning::recordView($userId, $lessonId);
                $state = StudentLearning::lessonState($userId, $lessonId);

                $student['completed']  = $state['completed'];
                $student['position']   = $state['position'];
                $student['resume']     = $state['resume'] ?? $state['position'];
                $student['media_key']  = (string) ($state['media_key'] ?? '');
                $student['watch_percent']  = (int) ($state['watch_percent'] ?? 0);
                $student['watch_seconds']  = (int) ($state['watched_seconds'] ?? 0);
                $student['watch_duration'] = (int) ($state['watch_duration'] ?? 0);
                $student['auto_complete_at'] = LearningRules::autoCompletePercent();
                $student['progress']   = StudentLearning::courseProgress($userId, (int) $view['id']);
            } catch (Throwable $exception) {
                Logger::error('courses.lesson_view_failed', [
                    'user_id'   => $userId,
                    'lesson_id' => $lessonId,
                    'message'   => $exception->getMessage(),
                ]);
            }

            if ($media['embed_url'] !== null) {
                $media['embed_url'] .= '&enablejsapi=1&origin=' . rawurlencode($this->origin());
            }
        }

        // Some legacy lessons repeat the course title. Avoid rendering the
        // same phrase twice in the document title.
        $seoTitle = $lesson['title'];
        if (mb_strtolower(trim((string) $lesson['title'])) !== mb_strtolower(trim((string) $view['title']))) {
            $seoTitle .= ' — ' . $view['title'];
        }

        $seo = $this->seo(
            $seoTitle,
            $lesson['description'] !== '' ? $lesson['description'] : $view['summary'],
            'noindex,follow'
        );

        $completedIds = array_map(
            static fn ($id): int => (int) $id,
            (array) ($student['completed_lesson_ids'] ?? [])
        );

        // Server-measured watching per lesson, so the sidebar can show how far a
        // student actually got instead of a bare tick or an empty bullet.
        $watchMap = (int) ($student['user_id'] ?? 0) > 0
            ? StudentLearning::watchMap((int) $student['user_id'], (int) $view['id'])
            : [];

        // Phase 25.7 — assignment block for this exact course only. The service
        // enforces enrollment + published course visibility; errors here must
        // never take the lesson player down.
        $courseAssignments = [
            'ok'               => true,
            'supported'        => false,
            'enrolled'         => false,
            'items'            => [],
            'incomplete_count' => 0,
            'total_count'      => 0,
        ];
        if ((int) ($student['user_id'] ?? 0) > 0) {
            try {
                $courseAssignments = Assignments::forCourseStudent(
                    (int) $student['user_id'],
                    (int) $view['id']
                );
            } catch (Throwable $exception) {
                Logger::error('courses.lesson_assignments_failed', [
                    'user_id'   => (int) $student['user_id'],
                    'course_id' => (int) $view['id'],
                    'message'   => $exception->getMessage(),
                ]);
            }
        }

        $assignmentsManageUrl = '';
        if (Auth::check()) {
            $roleName = (string) (Auth::currentRoleName() ?? '');
            if ($roleName === 'instructor') {
                $assignmentsManageUrl = url('instructor/assignments') . '?course_id=' . (int) $view['id'];
            } elseif (Auth::can('admin.access') && Auth::can('courses.manage')) {
                $assignmentsManageUrl = url('admin/assignments') . '?course_id=' . (int) $view['id'];
            }
        }

        return $this->privateResponse($this->view('courses.player', [
            'seo'          => $seo,
            'course'       => $view,
            'lesson'       => $lesson,
            'sectionTitle' => $sectionTitle,
            'media'        => $media,
            'position'     => $index === null ? 0 : $index + 1,
            'total'        => count($available),
            'previous'     => $previous,
            'next'         => $next,
            'curriculum'   => $this->curriculumView($sections, $view['slug'], $completedIds, $lessonId, $watchMap),
            'student'      => $student,
            'courseAssignments' => $courseAssignments,
            'assignmentsManageUrl' => $assignmentsManageUrl,
            'isBookmarked' => isset($student['user_id'])
                ? Study::isBookmarked((int) $student['user_id'], $lessonId)
                : false,
            'bodyClass'    => 'page-course page-course-player',
        ]));
    }

    /**
     * Enrollment and progress of the signed-in visitor for one course.
     * Guests get only the URLs needed for the sign-in prompts.
     *
     * @return array<string, mixed>
     */
    private function studentState(int $courseId, string $slug): array
    {
        $loginNext = '?next=' . rawurlencode(Request::path());

        $state = [
            'authenticated'       => false,
            'enrolled'            => false,
            'user_id'             => 0,
            'completed'           => false,
            'position'            => 0,
            'progress'            => null,
            'completed_lesson_ids' => [],
            'resume_url'          => url('courses/' . $slug),
            'dashboard_url'       => url('student'),
            'enroll_url'          => url('student/enroll'),
            'login_url'           => url('login') . $loginNext,
            'register_url'        => url('register') . $loginNext,
        ];

        $user = Auth::user();

        if ($user === null) {
            return $state;
        }

        $state['authenticated'] = true;
        $state['user_id']       = (int) $user['id'];

        if ($courseId <= 0) {
            return $state;
        }

        try {
            $enrollment = StudentLearning::enrollment((int) $user['id'], $courseId);
        } catch (Throwable $exception) {
            Logger::error('courses.student_state_failed', [
                'user_id'   => (int) $user['id'],
                'course_id' => $courseId,
                'message'   => $exception->getMessage(),
            ]);

            return $state;
        }

        if ($enrollment === null) {
            return $state;
        }

        $state['enrolled'] = true;

        try {
            $progress = StudentLearning::courseProgress((int) $user['id'], $courseId);
            $state['progress'] = $progress;
            $state['completed_lesson_ids'] = StudentLearning::completedLessonIds((int) $user['id'], $courseId);

            $resume = $progress['resume_lesson_id'];

            if ($resume !== null) {
                $state['resume_url'] = url('courses/' . $slug . '/lesson/' . (int) $resume);
            }
        } catch (Throwable $exception) {
            Logger::error('courses.student_progress_failed', [
                'user_id'   => (int) $user['id'],
                'course_id' => $courseId,
                'message'   => $exception->getMessage(),
            ]);
        }

        return $state;
    }

    private function origin(): string
    {
        $parts  = parse_url(base_url());
        $scheme = is_array($parts) ? (string) ($parts['scheme'] ?? 'https') : 'https';
        $host   = is_array($parts) ? (string) ($parts['host'] ?? 'localhost') : 'localhost';
        $port   = is_array($parts) && isset($parts['port']) ? ':' . (int) $parts['port'] : '';

        return $scheme . '://' . $host . $port;
    }

    /**
     * @param array<string, mixed> $course
     * @return array<string, mixed>
     */
    private function courseView(array $course): array
    {
        $isFree     = (bool) ($course['is_free'] ?? false);
        $pricing    = CoursePricing::effective($course);
        $priceVisible = CoursePricing::priceVisible($course);
        $salesEnabled = CoursePricing::salesEnabled($course);
        $enrollmentOpen = CoursePricing::enrollmentOpen($course);
        $price      = $pricing['price'];
        $discount   = $pricing['discount_active'] ? $pricing['discount'] : null;
        $finalPrice = $pricing['amount'];
        $level      = (string) ($course['level'] ?? '');
        $seconds    = max(0, (int) ($course['total_seconds'] ?? 0));
        $lessons    = max(0, (int) ($course['lesson_count'] ?? 0));
        $views      = max(0, (int) ($course['views_count'] ?? 0));

        $chips = [];

        foreach ((array) ($course['categories'] ?? []) as $category) {
            $chips[] = [
                'slug'  => (string) ($category['slug'] ?? ''),
                'title' => (string) ($category['title'] ?? ''),
                'icon'  => (string) ($category['icon'] ?? 'spark'),
                'url'   => url('courses') . '?category=' . rawurlencode((string) ($category['slug'] ?? '')),
            ];
        }

        return [
            'id'              => (int) ($course['id'] ?? 0),
            'slug'            => (string) ($course['slug'] ?? ''),
            'title'           => (string) ($course['title_ar'] ?? ''),
            'summary'         => (string) ($course['summary_ar'] ?? ''),
            'description'     => (string) ($course['description_ar'] ?? ''),
            'level'           => $level,
            'level_label'     => $level === '' ? '' : (string) __('admin.courses.levels.' . $level),
            'duration'        => (string) ($course['duration'] ?? ''),
            'is_free'         => $isFree,
            'is_featured'     => (bool) ($course['is_featured'] ?? false),
            'lessons_count'   => $lessons,
            'lessons_label'   => $lessons > 0
                ? (string) __('course_catalog.lessons', ['count' => $lessons])
                : '',
            'total_seconds'   => $seconds,
            'total_time'      => CourseCards::durationLabel($seconds),
            'views_count'     => $views,
            'views_label'     => $views > 0
                ? (string) __('course_catalog.views', ['count' => number_format($views)])
                : '',
            'categories'      => $chips,
            'price_visible'   => $priceVisible,
            'price_display'   => $isFree
                ? (string) __('course_public.free')
                : (!$priceVisible || $finalPrice === null ? '' : $this->money($finalPrice)),
            'price_original'  => !$isFree && $priceVisible && $discount !== null && $price !== null
                ? $this->money($price)
                : '',
            'has_discount'    => !$isFree && $priceVisible && $discount !== null && $price !== null,
            'price_value'     => $finalPrice,
            'discount_active' => (bool) $pricing['discount_active'],
            'discount_until'  => $pricing['discount_active'] && $pricing['ends_at'] !== null
                ? CoursePricing::displayDate($pricing['ends_at'])
                : null,
            'sales_enabled'   => $salesEnabled,
            'enrollment_open' => $enrollmentOpen,
            'purchasable'     => !$isFree && $salesEnabled && $enrollmentOpen
                && $finalPrice !== null && OrderService::available(),
            'price_unavailable_reason' => $isFree ? null : CoursePricing::checkoutBlockReason($course, true),
            'checkout_url'    => !$isFree && $salesEnabled && $enrollmentOpen
                ? url('student/checkout/' . (string) ($course['slug'] ?? ''))
                : '',
            'cover_url'       => (string) ($course['cover_url'] ?? ''),
            'instructor_id'   => isset($course['instructor_id']) && $course['instructor_id'] !== null
                ? (int) $course['instructor_id']
                : 0,
            'instructor_url'  => isset($course['instructor_id']) && (int) $course['instructor_id'] > 0
                ? url('instructors/' . (int) $course['instructor_id'])
                : '',
            'instructor_name' => (string) ($course['instructor_name'] ?? ''),
            'instructor_initials' => $this->initials((string) ($course['instructor_name'] ?? '')),
            'currency'        => (string) config('currency.code', ''),
        ];
    }

    /**
     * @param array<string, mixed> $lesson
     * @return array<string, mixed>
     */
    private function lessonView(array $lesson, string $slug): array
    {
        $id     = (int) $lesson['id'];
        $locked = (bool) ($lesson['locked'] ?? false);
        $isFree = (bool) ($lesson['is_free'] ?? false);
        $duration = isset($lesson['duration_seconds']) && $lesson['duration_seconds'] !== null
            ? (int) $lesson['duration_seconds']
            : null;

        $blocks = [];

        foreach ((array) ($lesson['blocks'] ?? []) as $block) {
            if (!is_array($block)) {
                continue;
            }

            if ((string) ($block['type'] ?? '') === 'youtube') {
                $embed = YouTube::embedUrlForId((string) ($block['youtube_id'] ?? ''));

                if ($embed === null) {
                    continue;
                }

                $block['embed_url'] = $embed
                    . '&enablejsapi=1&origin=' . rawurlencode($this->origin());
            }

            $blocks[] = $block;
        }

        return [
            'id'             => $id,
            'title'          => (string) ($lesson['title_ar'] ?? ''),
            'description'    => (string) ($lesson['description_ar'] ?? ''),
            'content_type'   => (string) ($lesson['content_type'] ?? 'text'),
            'duration_seconds' => $duration,
            'duration_label' => $duration !== null ? $this->durationLabel($duration) : '',
            'is_free'        => $isFree,
            'locked'         => $locked,
            'content'        => $lesson['content'] ?? null,
            'files'          => (array) ($lesson['files'] ?? []),
            'blocks'         => $blocks,
            'url'            => $locked
                ? url('courses/' . $slug) . '?lesson=' . $id
                : url('courses/' . $slug . '/lesson/' . $id),
            'watch_url'      => url('courses/' . $slug . '/lesson/' . $id),
        ];
    }

    /**
     * Sidebar-safe course outlines. Only titles, durations and access state
     * are copied; locked lesson bodies and file URLs never enter this payload.
     *
     * @param array<int, array<string, mixed>> $sections
     * @param array<int, int> $completedIds
     * @param array<int, int> $watchMap lesson id => watched percent
     * @return array<string, mixed>
     */
    private function curriculumView(
        array $sections,
        string $slug,
        array $completedIds,
        int $currentLessonId,
        array $watchMap = []
    ): array {
        $output = [];
        $total = 0;
        $completedCount = 0;
        $number = 0;

        foreach ($sections as $section) {
            $lessons = [];

            foreach ((array) ($section['lessons'] ?? []) as $lesson) {
                $id = (int) ($lesson['id'] ?? 0);

                if ($id <= 0) {
                    continue;
                }

                $number++;
                $total++;
                $locked = (bool) ($lesson['locked'] ?? false);
                $completed = in_array($id, $completedIds, true);

                if ($completed) {
                    $completedCount++;
                }

                $type = (string) ($lesson['content_type'] ?? 'text');
                $typeLabel = (string) __('student.player.content_types.' . $type);
                if ($typeLabel === 'student.player.content_types.' . $type) {
                    $typeLabel = (string) __('student.player.content_types.text');
                }

                $seconds = isset($lesson['duration_seconds']) && $lesson['duration_seconds'] !== null
                    ? (int) $lesson['duration_seconds']
                    : null;

                $lessons[] = [
                    'id'             => $id,
                    'number'         => $number,
                    'title'          => (string) ($lesson['title_ar'] ?? ''),
                    'duration_label' => $seconds !== null ? $this->durationLabel($seconds) : '',
                    'content_type'   => $type,
                    'type_label'     => $typeLabel,
                    'is_free'        => (bool) ($lesson['is_free'] ?? false),
                    'locked'         => $locked,
                    'completed'      => $completed,
                    'watch_percent'  => ($locked || $completed) ? 0 : max(0, min(100, (int) ($watchMap[$id] ?? 0))),
                    'current'        => $id === $currentLessonId,
                    'url'            => $locked
                        ? url('courses/' . $slug) . '?lesson=' . $id
                        : url('courses/' . $slug . '/lesson/' . $id),
                ];
            }

            if ($lessons === []) {
                continue;
            }

            $output[] = [
                'id'          => (int) ($section['id'] ?? 0),
                'title'       => (string) ($section['title_ar'] ?? ''),
                'summary'     => (string) ($section['summary_ar'] ?? ''),
                'lesson_count' => count($lessons),
                'lessons'     => $lessons,
            ];
        }

        return [
            'total'     => $total,
            'completed' => $completedCount,
            'sections'  => $output,
        ];
    }

    /**
     * Resolve the playable area for a free lesson. Anything that is not a
     * recognised YouTube URL is rejected rather than rendered as a link.
     *
     * @param array<string, mixed> $lesson
     * @return array<string, mixed>
     */
    private function lessonMedia(array $lesson): array
    {
        $type    = (string) ($lesson['content_type'] ?? 'text');
        $content = is_string($lesson['content'] ?? null) ? trim((string) $lesson['content']) : '';
        $embed   = null;
        $link    = null;
        $invalid = false;

        if ($type === 'video' && $content !== '') {
            $embed   = YouTube::embedUrl($content);
            $invalid = $embed === null;
        }

        if ($type === 'link' && $content !== '') {
            $link    = $this->safeExternalUrl($content);
            $invalid = $link === null;
        }

        $files = (array) ($lesson['files'] ?? []);
        $blocks = (array) ($lesson['blocks'] ?? []);

        // Blocks own their media now. A file that is already rendered inside a
        // block must not appear a second time in the standalone files list,
        // otherwise the retired "lesson files" section duplicates the player.
        if ($files !== [] && $blocks !== []) {
            $referenced = [];

            foreach ($blocks as $block) {
                if (!is_array($block)) {
                    continue;
                }

                $blockFileId = (int) ($block['file']['id'] ?? $block['file_id'] ?? 0);

                if ($blockFileId > 0) {
                    $referenced[$blockFileId] = true;
                }

                foreach ((array) ($block['images'] ?? []) as $image) {
                    $imageFileId = (int) ($image['file_id'] ?? $image['id'] ?? 0);

                    if ($imageFileId > 0) {
                        $referenced[$imageFileId] = true;
                    }
                }
            }

            if ($referenced !== []) {
                $files = array_values(array_filter(
                    $files,
                    static fn ($file): bool => !is_array($file) || !isset($referenced[(int) ($file['id'] ?? 0)])
                ));
            }
        }

        return [
            'type'       => $type,
            'text'       => $type === 'text' && $content !== '' ? $content : '',
            'embed_url'  => $embed,
            'link_url'   => $link,
            'invalid'    => $invalid,
            'files'      => $files,
        ];
    }

    /**
     * @param array<int, array<string, mixed>> $items
     * @return array<int, array<string, mixed>>
     */
    private function catalogItems(array $items): array
    {
        return CourseCards::map($items);
    }

    /**
     * @param array<string, mixed> $filters
     * @return array{search: string, level: string, category: string, price: string, duration: string, sort: string, page: string}
     */
    private function catalogFilters(): array
    {
        return [
            'search'   => Request::query('q', ''),
            'level'    => Request::query('level', ''),
            'category' => Request::query('category', ''),
            'price'    => Request::query('price', ''),
            'duration' => Request::query('duration', ''),
            'sort'     => Request::query('sort', ''),
            'page'     => Request::query('page', '1'),
        ];
    }

    /**
     * @param array<string, mixed> $filters
     * @return array{q: string, level: string, category: string, price: string, duration: string, sort: string, page: int}
     */
    private function catalogQuery(array $filters, int $page): array
    {
        $search = is_scalar($filters['search'] ?? null)
            ? mb_substr(trim((string) $filters['search']), 0, AdminCourses::MAX_SEARCH_LENGTH)
            : '';
        $level = is_scalar($filters['level'] ?? null)
            ? strtolower(trim((string) $filters['level']))
            : '';

        if (!in_array($level, AdminCourses::LEVELS, true)) {
            $level = '';
        }

        $category = is_scalar($filters['category'] ?? null)
            ? strtolower(trim((string) $filters['category']))
            : '';

        if ($category !== '' && preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*$/', $category) !== 1) {
            $category = '';
        }

        $price = is_scalar($filters['price'] ?? null) ? strtolower(trim((string) $filters['price'])) : '';

        if (!in_array($price, ['', 'free', 'paid'], true)) {
            $price = '';
        }

        $duration = is_scalar($filters['duration'] ?? null)
            ? strtolower(trim((string) $filters['duration']))
            : '';

        if (!in_array($duration, ['', 'short', 'medium', 'long'], true)) {
            $duration = '';
        }

        $sort = is_scalar($filters['sort'] ?? null) ? strtolower(trim((string) $filters['sort'])) : '';

        if (!in_array($sort, ['', 'default', 'newest', 'views'], true)) {
            $sort = '';
        }

        return [
            'q'        => $search,
            'level'    => $level,
            'category' => $category,
            'price'    => $price,
            'duration' => $duration,
            'sort'     => $sort,
            'page'     => max(1, $page),
        ];
    }

    /**
     * @param array<string, mixed> $filters
     * @param array<int, array<string, mixed>> $items
     * @param array{page: int, per_page: int, total: int, pages: int} $pagination
     * @param array{q: string, level: string, page: int} $query
     */
    private function catalogView(
        array $filters,
        array $items,
        array $pagination,
        array $query,
        bool $loadError,
        int $status = 200
    ): Response {
        $seo = $this->seo(
            (string) __('course_catalog.title'),
            (string) __('course_catalog.lead'),
            'index,follow'
        );
        $seo['jsonld'] = [
            Seo::breadcrumbSchema([
                ['name' => Seo::brand(), 'url' => base_url() . '/' . locale()],
                ['name' => (string) __('course_catalog.title'), 'url' => url('courses')],
            ]),
        ];

        return $this->publicResponse($this->view('courses.index', [
            'seo'        => $seo,
            'items'      => $items,
            'pagination' => $pagination,
            'query'      => $query,
            'summary'    => $this->catalogSummary($pagination),
            'levels'     => $this->levelOptions(),
            'categories' => CourseCatalog::categories(),
            'prices'     => $this->priceOptions(),
            'durations'  => $this->durationOptions(),
            'sorts'      => $this->sortOptions(),
            'loadError'  => $loadError,
            'bodyClass'  => 'page-courses',
        ], $status));
    }

    /**
     * @param array{page: int, per_page: int, total: int, pages: int} $pagination
     */
    private function catalogSummary(array $pagination): string
    {
        if ($pagination['total'] === 0) {
            return '';
        }

        return (string) __('course_catalog.summary', [
            'from'  => (($pagination['page'] - 1) * $pagination['per_page']) + 1,
            'to'    => min($pagination['total'], $pagination['page'] * $pagination['per_page']),
            'total' => $pagination['total'],
        ]);
    }

    /**
     * @param array<string, mixed> $result
     * @return array{page: int, per_page: int, total: int, pages: int}
     */
    private function pagination(array $result): array
    {
        $pagination = (array) ($result['pagination'] ?? []);

        return [
            'page'     => max(1, (int) ($pagination['page'] ?? 1)),
            'per_page' => max(1, (int) ($pagination['per_page'] ?? 12)),
            'total'    => max(0, (int) ($pagination['total'] ?? 0)),
            'pages'    => max(0, (int) ($pagination['pages'] ?? 0)),
        ];
    }

    /**
     * @return array{page: int, per_page: int, total: int, pages: int}
     */
    private function emptyPagination(): array
    {
        return ['page' => 1, 'per_page' => 12, 'total' => 0, 'pages' => 0];
    }

    /** @return array<int, array{value: string, label: string}> */
    private function levelOptions(): array
    {
        $options = [];

        foreach (AdminCourses::LEVELS as $level) {
            $options[] = [
                'value' => $level,
                'label' => (string) __('admin.courses.levels.' . $level),
            ];
        }

        return $options;
    }

    /** @return array<int, array{value: string, label: string}> */
    private function priceOptions(): array
    {
        return [
            ['value' => '', 'label' => (string) __('course_catalog.all_prices')],
            ['value' => 'free', 'label' => (string) __('course_catalog.price_free')],
            ['value' => 'paid', 'label' => (string) __('course_catalog.price_paid')],
        ];
    }

    /** @return array<int, array{value: string, label: string}> */
    private function durationOptions(): array
    {
        return [
            ['value' => '', 'label' => (string) __('course_catalog.all_durations')],
            ['value' => 'short', 'label' => (string) __('course_catalog.duration_short')],
            ['value' => 'medium', 'label' => (string) __('course_catalog.duration_medium')],
            ['value' => 'long', 'label' => (string) __('course_catalog.duration_long')],
        ];
    }

    /** @return array<int, array{value: string, label: string}> */
    private function sortOptions(): array
    {
        return [
            ['value' => '', 'label' => (string) __('course_catalog.sort_default')],
            ['value' => 'newest', 'label' => (string) __('course_catalog.sort_newest')],
            ['value' => 'views', 'label' => (string) __('course_catalog.sort_views')],
        ];
    }

    /**
     * @param array<string, mixed> $row
     */
    /**
     * @param array<string, mixed> $course
     * @return array<string, mixed>
     */
    private function courseSchema(array $course): array
    {
        $brand = (string) setting('brand.name', 'Novavix Academy');
        $description = $course['description'] !== '' ? $course['description'] : $course['summary'];
        $schema = [
            '@context'    => 'https://schema.org',
            '@type'       => 'Course',
            'name'        => $course['title'],
            'description' => $description,
            'inLanguage'  => 'ar',
            'provider'    => [
                '@type' => 'Organization',
                'name'  => $brand,
                'url'   => base_url(),
            ],
        ];

        if ($course['cover_url'] !== '') {
            $schema['image'] = $course['cover_url'];
        }

        if ($course['is_free']) {
            $schema['offers'] = [
                '@type'         => 'Offer',
                'price'         => '0',
                'priceCurrency' => (string) ($course['currency'] ?: 'EGP'),
                'category'      => 'Free',
            ];
        } elseif ($course['price_value'] !== null) {
            $schema['offers'] = [
                '@type'         => 'Offer',
                'price'         => (string) $course['price_value'],
                'priceCurrency' => (string) ($course['currency'] ?: 'EGP'),
                'availability'  => 'https://schema.org/InStock',
            ];
        }

        return $schema;
    }

    private function money(string $value): string
    {
        $formatted = number_format((float) $value, 2);
        $symbol    = trim((string) config('currency.symbol', ''));

        return $symbol === '' ? $formatted : $formatted . ' ' . $symbol;
    }

    /**
     * @param mixed $value
     */
    private function nullablePrice($value): ?string
    {
        if ($value === null) {
            return null;
        }

        $value = trim((string) $value);

        return $value === '' ? null : $value;
    }

    private function durationLabel(int $seconds): string
    {
        if ($seconds <= 0) {
            return '';
        }

        $hours   = intdiv($seconds, 3600);
        $minutes = intdiv($seconds % 3600, 60);
        $rest    = $seconds % 60;

        if ($hours > 0) {
            return sprintf('%d:%02d:%02d', $hours, $minutes, $rest);
        }

        return sprintf('%02d:%02d', $minutes, $rest);
    }

    private function safeExternalUrl(string $value): ?string
    {
        $value = trim($value);

        if ($value === '' || filter_var($value, FILTER_VALIDATE_URL) === false) {
            return null;
        }

        $parts = parse_url($value);

        if (!is_array($parts)) {
            return null;
        }

        $scheme = strtolower((string) ($parts['scheme'] ?? ''));

        if (!in_array($scheme, ['http', 'https'], true)) {
            return null;
        }

        return (string) ($parts['host'] ?? '') === '' ? null : $value;
    }

    private function initials(string $name): string
    {
        $parts = preg_split('/\s+/u', trim($name)) ?: [];
        $letters = '';

        foreach (array_slice($parts, 0, 2) as $part) {
            if ($part !== '') {
                $letters .= mb_substr($part, 0, 1);
            }
        }

        return $letters === '' ? '?' : mb_strtoupper($letters);
    }

    /** @param array<string, mixed> $data */
    private function json(array $data, int $status = 200): Response
    {
        return Response::json($data, $status)
            ->withHeader('Cache-Control', 'no-store, private')
            ->withHeader('X-Robots-Tag', 'noindex, nofollow');
    }

    private function jsonError(string $code, string $message, int $status): Response
    {
        return $this->json([
            'ok'    => false,
            'error' => ['code' => $code, 'message' => $message],
        ], $status);
    }

    private function publicResponse(Response $response): Response
    {
        return $response->withHeader('Cache-Control', 'no-store, private');
    }

    private function privateResponse(Response $response): Response
    {
        return $this->publicResponse($response)->withHeader('X-Robots-Tag', 'noindex, follow');
    }
}
