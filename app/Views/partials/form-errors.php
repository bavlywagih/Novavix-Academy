<?php

declare(strict_types=1);

/** @var array<string, string> $errors */
$errors = $errors ?? [];
?>
<?php if ($errors !== []): ?>
    <div class="alert-nv error" role="alert">
        <ul>
            <?php foreach (array_unique(array_values($errors)) as $message): ?>
                <li><?= e($message) ?></li>
            <?php endforeach; ?>
        </ul>
    </div>
<?php endif; ?>
