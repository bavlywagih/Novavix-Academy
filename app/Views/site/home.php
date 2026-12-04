<?php

declare(strict_types=1);

$steps  = lang_array('home.journey.steps');
$values = lang_array('home.values.items');
$pills  = lang_array('home.launch.pills');
$points = lang_array('home.hero.points');

$stepIcons = ['code', 'layers', 'spark'];
$valueIcons = ['code', 'layers', 'award', 'users'];
?>
<section class="hero" aria-labelledby="hero-title">
    <div class="hero-bg" aria-hidden="true"></div>

    <div class="nv-container hero-grid">
        <div class="hero-copy">
            <span class="chip">
                <span class="chip-dot" aria-hidden="true"></span>
                <?= e(__('home.hero.eyebrow')) ?>
            </span>

            <h1 id="hero-title" class="hero-title">
                <?= e(__('home.hero.title_1')) ?>
                <?= e(__('home.hero.title_2')) ?>
                <span class="grad-text"><?= e(__('home.hero.title_3')) ?></span>
            </h1>

            <p class="hero-lead"><?= e(__('home.hero.lead')) ?></p>

            <div class="hero-actions">
                <a class="btn btn-nv" href="#journey">
                    <?= e(__('home.hero.cta')) ?>
                    <?= icon('arrow-down', 'btn-icon') ?>
                </a>
                <a class="btn btn-ghost" href="#values"><?= e(__('home.hero.cta2')) ?></a>
            </div>

            <ul class="hero-points">
                <?php foreach ($points as $point): ?>
                    <li><?= icon('check', 'point-icon') ?><span><?= e((string) $point) ?></span></li>
                <?php endforeach; ?>
            </ul>
        </div>

        <div class="hero-visual" aria-hidden="true">
            <div class="visual-glow"></div>

            <div class="code-card" dir="ltr">
                <div class="code-head">
                    <span class="code-dots"><i></i><i></i><i></i></span>
                    <span class="code-file">novavix.config.js</span>
                </div>
                <pre class="code-body"><code><span class="tok-comment">// learn → build → create</span>
<span class="tok-key">const</span> path = [<span class="tok-str">'learn'</span>, <span class="tok-str">'build'</span>, <span class="tok-str">'create'</span>];

<span class="tok-key">for</span> (<span class="tok-key">const</span> step <span class="tok-key">of</span> path) {
  <span class="tok-fn">grow</span>(step);
}</code></pre>
                <div class="code-foot">
                    <span class="code-status"><span class="code-dot"></span>Novavix Academy</span>
                    <span class="code-ver">v<?= e(version()) ?></span>
                </div>
            </div>
        </div>
    </div>
</section>

<section class="section" id="journey" aria-labelledby="journey-title">
    <div class="nv-container">
        <header class="section-head">
            <span class="eyebrow"><?= e(__('home.journey.eyebrow')) ?></span>
            <h2 id="journey-title" class="section-title"><?= e(__('home.journey.title')) ?></h2>
            <p class="section-lead"><?= e(__('home.journey.lead')) ?></p>
        </header>

        <ol class="journey-grid">
            <?php foreach ($steps as $index => $step): ?>
                <li class="step-card">
                    <div class="step-top">
                        <span class="step-num"><?= e(str_pad((string) ($index + 1), 2, '0', STR_PAD_LEFT)) ?></span>
                        <span class="step-icon"><?= icon($stepIcons[$index] ?? 'spark') ?></span>
                    </div>
                    <h3 class="step-title"><?= e((string) ($step['title'] ?? '')) ?></h3>
                    <p class="step-text"><?= e((string) ($step['text'] ?? '')) ?></p>
                </li>
            <?php endforeach; ?>
        </ol>
    </div>
</section>

<section class="section section-alt" id="values" aria-labelledby="values-title">
    <div class="nv-container">
        <header class="section-head">
            <span class="eyebrow"><?= e(__('home.values.eyebrow')) ?></span>
            <h2 id="values-title" class="section-title"><?= e(__('home.values.title')) ?></h2>
            <p class="section-lead"><?= e(__('home.values.lead')) ?></p>
        </header>

        <div class="values-grid">
            <?php foreach ($values as $index => $value): ?>
                <article class="value-card">
                    <span class="value-icon"><?= icon($valueIcons[$index] ?? 'spark') ?></span>
                    <h3 class="value-title"><?= e((string) ($value['title'] ?? '')) ?></h3>
                    <p class="value-text"><?= e((string) ($value['text'] ?? '')) ?></p>
                </article>
            <?php endforeach; ?>
        </div>
    </div>
</section>

<section class="launch" id="status" aria-labelledby="launch-title">
    <div class="nv-container launch-inner">
        <div class="launch-copy">
            <span class="eyebrow"><?= e(__('home.launch.eyebrow')) ?></span>
            <h2 id="launch-title"><?= e(__('home.launch.title')) ?></h2>
            <p class="launch-lead"><?= e(__('home.launch.lead')) ?></p>

            <ul class="pills">
                <?php foreach ($pills as $pill): ?>
                    <li class="pill"><?= icon('check', 'pill-icon') ?><?= e((string) $pill) ?></li>
                <?php endforeach; ?>
            </ul>

            <p class="launch-note"><?= e(__('home.launch.note')) ?></p>
        </div>

        <?php if (is_dev()): ?>
            <div class="launch-actions">
                <a class="btn btn-nv" href="<?= e(url('skeleton')) ?>">
                    <?= icon('terminal', 'btn-icon') ?>
                    <?= e(__('home.launch.dev')) ?>
                </a>
            </div>
        <?php endif; ?>
    </div>
</section>
