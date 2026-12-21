<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public $withinTransaction = false;

    private const NAME = 'articles_related_publication_idx';

    private const COLUMNS = ['category_id', 'status', 'published_at', 'id'];

    public function up(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            $invalid = DB::selectOne('SELECT 1 FROM pg_index WHERE indexrelid = to_regclass(?) AND NOT indisvalid', [self::NAME]);
            if ($invalid) {
                $this->down();
            }
            DB::statement('CREATE INDEX CONCURRENTLY IF NOT EXISTS '.self::NAME.' ON articles ('.implode(', ', self::COLUMNS).') WHERE deleted_at IS NULL');

            return;
        }
        if (! Schema::hasIndex('articles', self::NAME)) {
            Schema::table('articles', function (Blueprint $table): void {
                $table->index(self::COLUMNS, self::NAME);
            });
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('DROP INDEX CONCURRENTLY IF EXISTS '.self::NAME);

            return;
        }
        if (Schema::hasIndex('articles', self::NAME)) {
            Schema::table('articles', function (Blueprint $table): void {
                $table->dropIndex(self::NAME);
            });
        }
    }
};
