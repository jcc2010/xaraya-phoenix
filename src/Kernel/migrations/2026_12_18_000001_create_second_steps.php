<?php

declare(strict_types=1);

use Xaraya\Kernel\Db\Migrations\Migration;
use Xaraya\Kernel\Db\Schema\Blueprint;
use Xaraya\Kernel\Db\Schema\Schema;

/** The second step at sign-in: an account's app secret, and its recovery codes (only the sha256 of each). */
return new class extends Migration {
    public function up(Schema $schema): void
    {
        $schema->create('second_steps', function (Blueprint $t): void {
            $t->ulid('user_id');
            $t->string('kind', 16);
            $t->string('secret', 64);
            // The 30-second step of the last code used, so no code works twice.
            $t->int('last_step')->default(0);
            $t->datetime('created_at');
            $t->primary('user_id', 'kind');
            $t->foreign('user_id', 'users');
        });
        $schema->create('recovery_codes', function (Blueprint $t): void {
            $t->ulid('user_id');
            $t->string('code_hash', 64);
            $t->datetime('used_at')->nullable();
            $t->primary('user_id', 'code_hash');
            $t->foreign('user_id', 'users');
        });
    }

    public function down(Schema $schema): void
    {
        $schema->drop('recovery_codes');
        $schema->drop('second_steps');
    }
};
