<?php

declare(strict_types=1);

namespace App\Controllers;

final class InstructorQuizzesController extends QuizManagementController
{
    protected function area(): string
    {
        return 'instructor';
    }

    protected function basePath(): string
    {
        return 'instructor/quizzes';
    }
}
