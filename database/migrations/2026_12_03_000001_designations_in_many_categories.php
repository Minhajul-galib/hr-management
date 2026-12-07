<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A designation is no longer tied to one category. The Categories set page arranges the one master
 * list of designations into as many categories as the company needs, by drag and drop, and the same
 * designation may sit in several of them (an Executive can be both Merchandising and General).
 *
 * So the category moves off the designation and into a membership table, which also carries the
 * designation's place in that category (serial, 1 upwards, from the drag order). The designation
 * keeps its own serial for the master list.
 *
 * Every designation saved so far joins the one category it had, in its old serial order.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('designation_category_designation')) {
            Schema::create('designation_category_designation', function (Blueprint $table) {
                $table->id();
                $table->foreignId('designation_category_id')->constrained()->cascadeOnDelete();
                $table->foreignId('designation_id')->constrained()->cascadeOnDelete();
                // Its place in this category only: each category counts from 1 on its own.
                $table->unsignedInteger('serial')->default(0);
                $table->timestamps();

                $table->unique(['designation_category_id', 'designation_id']);
                $table->index(['designation_category_id', 'serial']);
            });
        }

        if (! Schema::hasColumn('designations', 'designation_category_id')) {
            return;
        }

        // The category each designation is in now, keeping its order.
        $now = now();
        $rows = DB::table('designations')
            ->whereNotNull('designation_category_id')
            ->orderBy('designation_category_id')->orderBy('serial')->orderBy('id')
            ->get(['id', 'designation_category_id', 'serial']);

        $seen = [];
        foreach ($rows->chunk(500) as $chunk) {
            $insert = [];
            foreach ($chunk as $row) {
                $category = (int) $row->designation_category_id;
                $seen[$category] = ($seen[$category] ?? 0) + 1;
                $insert[] = [
                    'designation_category_id' => $category,
                    'designation_id' => (int) $row->id,
                    'serial' => $seen[$category],
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }
            DB::table('designation_category_designation')->insert($insert);
        }

        Schema::table('designations', function (Blueprint $table) {
            $table->dropForeign(['designation_category_id']);
            $table->dropIndex(['designation_category_id', 'serial']);
            $table->dropColumn('designation_category_id');
        });
    }

    public function down(): void
    {
        if (! Schema::hasColumn('designations', 'designation_category_id')) {
            // Back to one category each: the first one a designation was put in.
            $first = DB::table('designation_category_designation')
                ->orderBy('designation_id')->orderBy('serial')->orderBy('id')
                ->get(['designation_id', 'designation_category_id'])
                ->keyBy('designation_id');

            $fallback = DB::table('designation_categories')->orderBy('id')->value('id')
                ?? DB::table('designation_categories')->insertGetId(['name' => 'General', 'created_at' => now(), 'updated_at' => now()]);

            Schema::table('designations', function (Blueprint $table) {
                $table->unsignedBigInteger('designation_category_id')->nullable()->after('id');
            });

            foreach ($first as $designationId => $row) {
                DB::table('designations')->where('id', $designationId)
                    ->update(['designation_category_id' => $row->designation_category_id]);
            }
            DB::table('designations')->whereNull('designation_category_id')->update(['designation_category_id' => $fallback]);

            Schema::table('designations', function (Blueprint $table) {
                $table->unsignedBigInteger('designation_category_id')->nullable(false)->change();
                $table->foreign('designation_category_id')->references('id')->on('designation_categories')->restrictOnDelete();
                $table->index(['designation_category_id', 'serial']);
            });
        }

        Schema::dropIfExists('designation_category_designation');
    }
};
