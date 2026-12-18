<h1><?= $x->e($x->t('Enter your code')) ?></h1>
<?php if ($error): ?>
<p class="form-error" id="code-error" role="alert"><?= $x->e($x->t($error, ['minutes' => $minutes])) ?></p>
<?php endif ?>
<form class="auth-form" method="post" action="<?= $x->e($x->url('auth.code.submit')) ?>">
<?= $x->csrf() ?>
<p>
<label for="code"><?= $x->e($x->t('Code')) ?></label>
<input id="code" name="code" autocomplete="one-time-code" autocapitalize="none" spellcheck="false" required autofocus<?php if ($error): ?> aria-invalid="true"<?php endif ?> aria-describedby="code-hint<?= $error ? ' code-error' : '' ?>">
<span class="form-hint" id="code-hint"><?= $x->e($x->t('The 6 digits your authenticator app shows now. Without your phone, use one of your recovery codes.')) ?></span>
</p>
<p><button type="submit"><?= $x->e($x->t('Log in')) ?></button></p>
</form>
<p><a href="<?= $x->e($x->url('auth.login')) ?>"><?= $x->e($x->t('Back to log in')) ?></a></p>
