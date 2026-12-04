<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('packages', function (Blueprint $table) {
            $table->boolean('burst_enabled')->default(false)->after('speed_upload_mbps');
            $table->string('burst_limit_download', 20)->nullable()->after('burst_enabled');
            $table->string('burst_limit_upload', 20)->nullable()->after('burst_limit_download');
            $table->string('burst_threshold_download', 20)->nullable()->after('burst_limit_upload');
            $table->string('burst_threshold_upload', 20)->nullable()->after('burst_threshold_download');
            $table->unsignedSmallInteger('burst_time_download')->nullable()->after('burst_threshold_upload');
            $table->unsignedSmallInteger('burst_time_upload')->nullable()->after('burst_time_download');
            $table->unsignedTinyInteger('priority')->nullable()->after('burst_time_upload');
            $table->string('min_limit_download', 20)->nullable()->after('priority');
            $table->string('min_limit_upload', 20)->nullable()->after('min_limit_download');
        });
    }

    public function down(): void
    {
        Schema::table('packages', function (Blueprint $table) {
            $table->dropColumn([
                'burst_enabled',
                'burst_limit_download',
                'burst_limit_upload',
                'burst_threshold_download',
                'burst_threshold_upload',
                'burst_time_download',
                'burst_time_upload',
                'priority',
                'min_limit_download',
                'min_limit_upload',
            ]);
        });
    }
};
