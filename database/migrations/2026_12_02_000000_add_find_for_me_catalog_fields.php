<?php

use App\Support\Branches\PhilippineLocalities;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('spa_branches', function (Blueprint $table) {
            $table->string('locality_code', 10)->nullable()->index();
        });

        Schema::create('branch_service_specialties', function (Blueprint $table) {
            $table->foreignId('spa_branch_id')->constrained('spa_branches')->cascadeOnDelete();
            $table->foreignId('service_id')->constrained('services')->cascadeOnDelete();
            $table->primary(['spa_branch_id', 'service_id']);
            $table->index('service_id');
        });

        $localities = new PhilippineLocalities;
        DB::table('spa_branches')->whereNotNull('formatted_address')->select('id', 'formatted_address')
            ->chunkById(200, function ($branches) use ($localities) {
                foreach ($branches as $branch) {
                    $code = $localities->fromAddress($branch->formatted_address);
                    if ($code !== null) {
                        DB::table('spa_branches')->where('id', $branch->id)->update(['locality_code' => $code]);
                    }
                }
            });
    }

    public function down(): void
    {
        Schema::dropIfExists('branch_service_specialties');
        Schema::table('spa_branches', function (Blueprint $table) {
            $table->dropIndex(['locality_code']);
            $table->dropColumn('locality_code');
        });
    }
};
