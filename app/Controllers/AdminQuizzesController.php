<?php

declare(strict_types=1);

namespace App\Controllers;

final class AdminQuizzesController extends QuizManagementController
{
    protected function area(): string
    {
        return 'admin';
    }

    protected function basePath(): string
    {
        return 'admin/quizzes';
    }
}
