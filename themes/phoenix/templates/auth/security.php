<h1><?= $x->e($x->t('Sign-in security')) ?></h1>
<?php if ($error): ?>
<p class="form-error" id="security-error" role="alert"><?= $x->e($x->t($error, ['minutes' => $minutes])) ?></p>
<?php endif ?>
<?php if (!$on): ?>
<p><?= $x->e($x->t('The second step is off: your password alone signs you in. With it on, signing in also asks for a code from an authenticator app on your phone, so a stolen password is not enough.')) ?></p>
<form class="auth-form" method="post" action="<?= $x->e($x->url('account.security.begin')) ?>">
<?= $x->csrf() ?>
<p>
<label for="begin-password"><?= $x->e($x->t('Your password')) ?></label>
<input id="begin-password" name="password" type="password" autocomplete="current-password" required<?php if ($form === 'begin'): ?> aria-invalid="true" aria-describedby="security-error"<?php endif ?>>
</p>
<p><button type="submit"><?= $x->e($x->t('Set up the second step')) ?></button></p>
</form>
<?php else: ?>
<p><?= $x->e($x->t('The second step is on: signing in asks for your password and a code.')) ?> <?= $x->e($x->t('You have {left} recovery codes left.', ['left' => $left])) ?></p>
<h2><?= $x->e($x->t('New recovery codes')) ?></h2>
<p><?= $x->e($x->t('New codes replace the old ones, which then stop working.')) ?></p>
<form class="auth-form" method="post" action="<?= $x->e($x->url('account.security.codes')) ?>">
<?= $x->csrf() ?>
<p>
<label for="codes-password"><?= $x->e($x->t('Your password')) ?></label>
<input id="codes-password" name="password" type="password" autocomplete="current-password" required<?php if ($form === 'codes'): ?> aria-invalid="true" aria-describedby="security-error"<?php endif ?>>
</p>
<p>
<label for="codes-code"><?= $x->e($x->t('Code')) ?></label>
<input id="codes-code" name="code" autocomplete="one-time-code" autocapitalize="none" spellcheck="false" required<?php if ($form === 'codes'): ?> aria-invalid="true" aria-describedby="security-error"<?php endif ?>>
</p>
<p><button type="submit"><?= $x->e($x->t('Make new recovery codes')) ?></button></p>
</form>
<h2><?= $x->e($x->t('Turn it off')) ?></h2>
<?php if ($required): ?>
<p><?= $x->e($x->t('This site requires the second step for your account, so it cannot be turned off.')) ?></p>
<?php else: ?>
<form class="auth-form" method="post" action="<?= $x->e($x->url('account.security.off')) ?>">
<?= $x->csrf() ?>
<p>
<label for="off-password"><?= $x->e($x->t('Your password')) ?></label>
<input id="off-password" name="password" type="password" autocomplete="current-password" required<?php if ($form === 'off'): ?> aria-invalid="true" aria-describedby="security-error"<?php endif ?>>
</p>
<p>
<label for="off-code"><?= $x->e($x->t('Code')) ?></label>
<input id="off-code" name="code" autocomplete="one-time-code" autocapitalize="none" spellcheck="false" required<?php if ($form === 'off'): ?> aria-invalid="true" aria-describedby="security-error"<?php endif ?>>
</p>
<p><button type="submit"><?= $x->e($x->t('Turn off the second step')) ?></button></p>
</form>
<?php endif ?>
<?php endif ?>
