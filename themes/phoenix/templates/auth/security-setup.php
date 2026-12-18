<h1><?= $x->e($x->t('Set up the second step')) ?></h1>
<?php if ($required): ?>
<p><?= $x->e($x->t('This site requires a second step for your account. Set it up to finish logging in.')) ?></p>
<?php endif ?>
<?php if ($error): ?>
<p class="form-error" id="code-error" role="alert"><?= $x->e($x->t($error)) ?></p>
<?php endif ?>
<p><?= $x->e($x->t('Scan this picture with an authenticator app. Most password managers have one built in.')) ?></p>
<p><img class="setup-qr" src="<?= $x->e($qr) ?>" width="240" height="240" alt="<?= $x->e($x->t('QR code holding the key below')) ?>"></p>
<p><?= $x->e($x->t('Or type this key into the app:')) ?> <code class="setup-key"><?= $x->e($key) ?></code></p>
<form class="auth-form" method="post" action="<?= $x->e($x->url('account.security.setup.submit')) ?>">
<?= $x->csrf() ?>
<p>
<label for="code"><?= $x->e($x->t('Code')) ?></label>
<input id="code" name="code" inputmode="numeric" autocomplete="one-time-code" required<?php if ($error): ?> aria-invalid="true"<?php endif ?> aria-describedby="code-hint<?= $error ? ' code-error' : '' ?>">
<span class="form-hint" id="code-hint"><?= $x->e($x->t('The 6 digits the app shows now.')) ?></span>
</p>
<p><button type="submit"><?= $x->e($x->t('Turn on the second step')) ?></button></p>
</form>
