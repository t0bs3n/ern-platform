<?php

namespace Tests\Feature\Teaching;

use App\Mail\MyLecturesLink;
use App\Models\LectureProposal;
use App\Models\User;
use App\Teaching\ProposalLinkResender;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/** R1-72: the server's database takes "é" and "e" for the same letter. Only on MySQL and MariaDB. All people are invented. */
class MyLecturesResendOnMysqlTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        if (! in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            $this->markTestSkipped('The collation of the e-mail column exists only on MySQL and MariaDB.');
        }
        Mail::fake();
    }

    public function test_a_look_alike_address_gets_no_link_and_the_real_link_keeps_working(): void
    {
        $proposal = LectureProposal::factory()->create(['email' => 'speaker@example.test']);
        $hash = $proposal->fresh()->token_hash;
        // The trap is real: the database finds the row under the other address.
        $this->assertSame(1, LectureProposal::where('email', 'speaker@éxample.test')->count());

        ProposalLinkResender::send('speaker@éxample.test');

        Mail::assertNothingSent();
        $this->assertSame($hash, $proposal->fresh()->token_hash);

        ProposalLinkResender::send('speaker@example.test');
        Mail::assertSent(MyLecturesLink::class, 1);
    }

    /** Other spellings of one address share the limit of "Forgot your password?", so they cannot fill an inbox. */
    public function test_the_reset_limit_counts_all_spellings_of_an_account_as_one(): void
    {
        User::factory()->create(['email' => 'member@example.test']);
        $spellings = ['member@example.test', 'mémber@example.test', 'membér@example.test', 'mémbér@example.test', 'MEMBER@example.test', 'mèmber@example.test', 'membèr@example.test', 'mêmber@example.test'];
        $codes = [];
        foreach ($spellings as $i => $email) {
            $codes[] = $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.'.($i + 1)])->post('/members/forgot-password', ['email' => $email])->getStatusCode();
        }
        $this->assertSame([302, 302, 302, 429, 429, 429, 429, 429], $codes);
    }
}
