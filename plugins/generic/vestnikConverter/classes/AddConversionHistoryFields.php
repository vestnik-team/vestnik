<?php

namespace APP\plugins\generic\vestnikConverter\classes;

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class AddConversionHistoryFields extends Migration
{
    public function up(): void
    {
        $columns = array_diff(
            ['publication_id', 'source_name', 'created_at', 'finished_at'],
            Schema::getColumnListing(ConversionJobs::TABLE),
        );
        if (!$columns) {
            return;
        }

        Schema::table(ConversionJobs::TABLE, function (Blueprint $table) use ($columns) {
            foreach ($columns as $column) {
                if ($column === 'source_name') {
                    $table->text($column)->nullable();
                } else {
                    $table->unsignedBigInteger($column)->nullable();
                }
            }
        });
    }
}
