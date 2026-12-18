<h1><?= $x->e($x->t('Your recovery codes')) ?></h1>
<?php if ($turnedOn): ?>
<p class="form-notice" role="status"><?= $x->e($x->t('The second step is on. Your other sessions have been logged out.')) ?></p>
<?php endif ?>
<p><?= $x->e($x->t('Save these codes now, somewhere other than your phone: this page shows them only once. Each one signs you in once, in place of a code from the app.')) ?></p>
<ul class="recovery-codes">
<?php foreach ($codes as $code): ?>
<li><code><?= $x->e($code) ?></code></li>
<?php endforeach ?>
</ul>
<p><a href="<?= $x->e($next) ?>"><?= $x->e($x->t('I have saved them, continue')) ?></a></p>
