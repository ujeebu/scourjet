<?php
namespace App\Lib\Harvester\Store;

use Taphra\SchemaBuilder;
use Taphra\SqlDatabaseConnection;

final class Schema
{
    public static function create(SqlDatabaseConnection $conn): void
    {
        $s = new SchemaBuilder($conn);

        if (!$s->hasTable('rows')) {
            $s->create('rows', function ($t) {
                $t->id();
                $t->string('job', 120)->index();
                $t->integer('run_id')->nullable();
                $t->string('dedup_key', 191)->index();
                $t->text('data');
                $t->text('provenance')->nullable();
                $t->float('score')->default(0);
                $t->string('status', 20)->default('new');
                $t->text('missing_fields')->nullable();
                $t->integer('credits_cost')->default(0);
                $t->timestamps();
            });
        }
        if (!$s->hasTable('runs')) {
            $s->create('runs', function ($t) {
                $t->id();
                $t->string('job', 120)->index();
                $t->dateTime('started_at')->nullable();
                $t->dateTime('finished_at')->nullable();
                $t->text('plan')->nullable();
                $t->integer('total_rows')->default(0);
                $t->integer('total_credits')->default(0);
                $t->string('stop_reason', 60)->nullable();
            });
        }
        if (!$s->hasTable('iterations')) {
            $s->create('iterations', function ($t) {
                $t->id();
                $t->integer('run_id')->index();
                $t->integer('n');
                $t->integer('new_rows')->default(0);
                $t->integer('total_rows')->default(0);
                $t->integer('credits_iter')->default(0);
                $t->integer('credits_cumulative')->default(0);
                $t->text('notes')->nullable();
                $t->timestamps();
            });
        }
        if (!$s->hasTable('feedback')) {
            $s->create('feedback', function ($t) {
                $t->id();
                $t->string('job', 120)->index();
                $t->integer('run_id')->nullable();
                $t->integer('row_id')->nullable();
                $t->string('verdict', 12);
                $t->text('reason')->nullable();
                $t->timestamps();
            });
        }
        if (!$s->hasTable('steering')) {
            $s->create('steering', function ($t) {
                $t->id();
                $t->string('job', 120)->index();
                $t->integer('version')->default(1);
                $t->text('profile');
                $t->timestamps();
            });
        }
    }
}
