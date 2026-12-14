<?php

namespace Tests\Unit\Certificate;

use App\Models\ResidentManagement\Demographic\Resident;
use App\Services\CertificateService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Representative and transient-verifier options are limited to active
 * members of the owner's household, then of other households in its clan.
 */
class CertificateRelatedResidentsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('clan', function (Blueprint $table) {
            $table->integer('clan_id')->primary();
            $table->string('clan_name');
        });
        Schema::create('household', function (Blueprint $table) {
            $table->integer('household_id')->primary();
            $table->integer('clan_id')->nullable();
        });
        Schema::create('resident_status', function (Blueprint $table) {
            $table->integer('resident_status_id')->primary();
            $table->string('resident_status');
        });
        Schema::create('sex', function (Blueprint $table) {
            $table->integer('sex_id')->primary();
            $table->string('sex');
        });
        Schema::create('relationship_to_hh', function (Blueprint $table) {
            $table->integer('relationship_to_hh_id')->primary();
            $table->string('relationship_to_hh');
        });
        Schema::create('suffix', function (Blueprint $table) {
            $table->integer('suffix_id')->primary();
            $table->string('suffix');
        });
        Schema::create('resident', function (Blueprint $table) {
            $table->integer('resident_id')->primary();
            $table->integer('household_id');
            $table->integer('clan_id')->nullable();
            $table->integer('sex_id')->nullable();
            $table->integer('relationship_to_hh_id')->nullable();
            $table->integer('resident_status_id')->default(1);
            $table->integer('suffix_id')->default(1);
            $table->string('first_name');
            $table->string('middle_name')->nullable();
            $table->string('last_name');
            $table->date('date_of_birth')->nullable();
        });

        DB::table('clan')->insert([['clan_id' => 1, 'clan_name' => 'Bayang'], ['clan_id' => 2, 'clan_name' => 'Other']]);
        DB::table('household')->insert([
            ['household_id' => 10, 'clan_id' => 1],
            ['household_id' => 11, 'clan_id' => 1],
            ['household_id' => 12, 'clan_id' => 2],
        ]);
        DB::table('resident_status')->insert([
            ['resident_status_id' => 1, 'resident_status' => 'Active'],
            ['resident_status_id' => 2, 'resident_status' => 'Moved Out'],
        ]);
        DB::table('sex')->insert([['sex_id' => 1, 'sex' => 'Male'], ['sex_id' => 2, 'sex' => 'Female']]);
        DB::table('relationship_to_hh')->insert([
            ['relationship_to_hh_id' => 1, 'relationship_to_hh' => 'Head'],
            ['relationship_to_hh_id' => 3, 'relationship_to_hh' => 'Son'],
        ]);
        DB::table('suffix')->insert(['suffix_id' => 1, 'suffix' => 'Not Applicable']);

        $row = fn (int $id, int $household, string $first, array $extra = []) => array_merge([
            'resident_id' => $id,
            'household_id' => $household,
            'clan_id' => null,
            'sex_id' => 1,
            'relationship_to_hh_id' => 1,
            'resident_status_id' => 1,
            'suffix_id' => 1,
            'first_name' => $first,
            'middle_name' => null,
            'last_name' => 'Dela Cruz',
            'date_of_birth' => '1980-01-01',
        ], $extra);

        DB::table('resident')->insert([
            $row(1, 10, 'Owner', ['relationship_to_hh_id' => 3, 'date_of_birth' => '2012-05-01']),
            $row(2, 10, 'Father'),
            $row(3, 10, 'Gone', ['resident_status_id' => 2]),
            $row(4, 11, 'Cousin', ['sex_id' => 2]),
            $row(5, 12, 'Stranger'),
        ]);
    }

    public function test_lists_household_then_clan_members_only(): void
    {
        $service = app(CertificateService::class);
        $related = $service->relatedResidents(Resident::query()->findOrFail(1));

        $this->assertSame([2], array_column($related['household'], 'resident_id'));
        $this->assertSame([4], array_column($related['clan'], 'resident_id'));
        $this->assertSame('Bayang', $related['clan_name']);
        $this->assertSame('he/him/his', $related['household'][0]['pronouns']);
        $this->assertSame('Head', $related['household'][0]['relationship_to_hh']);
        $this->assertSame('she/her/hers', $related['clan'][0]['pronouns']);
    }

    public function test_clan_search_filters_by_name(): void
    {
        $service = app(CertificateService::class);

        $this->assertSame([], $service->relatedResidents(Resident::query()->findOrFail(1), 'zzz')['clan']);
        $this->assertCount(1, $service->relatedResidents(Resident::query()->findOrFail(1), 'cous')['clan']);
    }

    public function test_household_without_clan_lists_household_only(): void
    {
        DB::table('household')->where('household_id', 10)->update(['clan_id' => null]);

        $related = app(CertificateService::class)->relatedResidents(Resident::query()->findOrFail(1));

        $this->assertSame([2], array_column($related['household'], 'resident_id'));
        $this->assertSame([], $related['clan']);
        $this->assertNull($related['clan_name']);
    }
}
