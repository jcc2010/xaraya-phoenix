<section class="blog-now" aria-labelledby="blog-now-heading">
<h2 id="blog-now-heading" class="now-heading"><?= $x->e($x->t('Now')) ?></h2>
<ul class="now-list">
<?php foreach ($now['items'] as $item): ?>
<li class="now-card">
<?php if ($item['image'] !== null): ?>
<span class="now-cover"><img src="<?= $x->e($item['image']) ?>" alt="" loading="lazy" decoding="async" referrerpolicy="no-referrer"></span>
<?php endif ?>
<span class="now-verb"><?= $x->e($item['label']) ?></span>
<p class="now-title"><?php if ($item['url'] !== null): ?><a href="<?= $x->e($item['url']) ?>"><?= $x->e($item['title']) ?></a><?php else: ?><?= $x->e($item['title']) ?><?php endif ?><?php if ($item['year'] !== null): ?> <span class="now-year">(<?= $x->e((string) $item['year']) ?>)</span><?php endif ?></p>
<?php if ($item['maker'] !== null): ?>
<p class="now-maker"><?= $x->e($item['maker']) ?></p>
<?php endif ?>
</li>
<?php endforeach ?>
</ul>
<?php if ($now['total'] > count($now['items']) && $now['url'] !== null): ?>
<p class="now-more"><a href="<?= $x->e($now['url']) ?>"><?= $x->e($x->t('All {n}', ['n' => $now['total']])) ?></a></p>
<?php endif ?>
</section>
