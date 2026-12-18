<div class="gallery">
<?php foreach ($images as $image): ?>
<img src="<?= $x->e($image['url']) ?>" alt="" loading="lazy" referrerpolicy="no-referrer"<?php if ($image['width'] !== null && $image['height'] !== null): ?> width="<?= $x->e($image['width']) ?>" height="<?= $x->e($image['height']) ?>"<?php endif ?><?php if (($image['srcset'] ?? null) !== null): ?> srcset="<?= $x->e($image['srcset']) ?>" sizes="(min-width: 24rem) 20rem, calc(100vw - 2rem)"<?php endif ?>>
<?php endforeach ?>
</div>
