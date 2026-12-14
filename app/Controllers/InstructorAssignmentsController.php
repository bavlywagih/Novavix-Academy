<?php

declare(strict_types=1);

namespace App\Controllers;

/**
 * Instructor assignment workspace. Only the URL prefix and shell differ from
 * the admin controller; ownership is enforced inside Assignments using the
 * session actor and each course's instructor/creator.
 */
final class InstructorAssignmentsController extends AdminAssignmentsController
{
    protected function area(): string
    {
        return 'instructor';
    }

    protected function basePath(): string
    {
        return 'instructor/assignments';
    }
}
