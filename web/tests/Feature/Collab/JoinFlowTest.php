<?php

namespace Tests\Feature\Collab;

use App\Models\Code;
use App\Models\Codebook;
use App\Models\Project;
use App\Models\User;
use App\Services\Collab\Collab;
use App\Services\Collab\Invites;
use App\Services\Collab\NodeIdentity;
use App\Services\Collab\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;

/**
 * Joining a project on a computer that is already set up for Tailscale must
 * never ask for a new sign-in: it reconnects, waits for approval, or says
 * exactly what is missing.
 */
class JoinFlowTest extends CollabTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->addNode('alice', '100.64.0.1');
        $this->addNode('bob', '100.64.0.2');
    }

    private function shareInvite(): string
    {
        $this->on('alice');
        $project = $this->makeProject();
        Seeder::enable($project);

        return Invites::create($project, $project->creating_user_id, 'assistant', 'share', null, 'https://login.tailscale.com/admin/invite/s1')['text'];
    }

    private function keyInvite(): string
    {
        $this->on('alice');
        $project = $this->makeProject();
        Seeder::enable($project);

        return Invites::create($project, $project->creating_user_id, 'assistant', 'paste', 'tskey-auth-kONE-abc')['text'];
    }

    /** Bob's computer as the launcher reports it. */
    private function bobIs(string $state, bool $signedIn, bool $started, array $tags = []): User
    {
        $this->on('bob');
        $this->tailnetState = $state;
        $this->tailnetSignedIn = $signedIn;
        $this->tailnetStarted = $started;
        $this->tailnetTags = $tags;

        return User::factory()->create(['name' => 'Bob Joiner']);
    }

    public function test_a_computer_that_is_reconnecting_is_not_asked_to_sign_in(): void
    {
        $text = $this->shareInvite();
        $user = $this->bobIs('Starting', signedIn: true, started: true);

        $r = Invites::accept($user->id, $text);
        $this->assertSame('needs_connection', $r['status']);
        $this->assertSame('starting', $r['reason']);
        $this->assertStringContainsString('reconnecting', $r['message']);
        $this->assertSame([], Invites::pendingJoins());

        // once it is connected, the same invitation goes through
        $this->tailnetState = 'Running';
        $this->assertSame('needs_share', Invites::accept($user->id, $text)['status']);
    }

    public function test_a_disconnected_computer_is_asked_to_reconnect_not_to_sign_in(): void
    {
        $text = $this->shareInvite();
        $user = $this->bobIs('Stopped', signedIn: true, started: false);
        $r = Invites::accept($user->id, $text);
        $this->assertSame('needs_connection', $r['status']);
        $this->assertSame('paused', $r['reason']);
    }

    public function test_a_computer_waiting_for_approval_says_so(): void
    {
        $text = $this->shareInvite();
        $user = $this->bobIs('NeedsMachineAuth', signedIn: false, started: true);
        $this->assertSame('approval', Invites::accept($user->id, $text)['reason']);
    }

    public function test_a_computer_that_never_signed_in_is_asked_to_sign_in(): void
    {
        $text = $this->shareInvite();
        $user = $this->bobIs('Stopped', signedIn: false, started: false);
        $this->assertSame('signin', Invites::accept($user->id, $text)['reason']);
    }

    public function test_a_tagged_computer_gets_a_clear_message_instead_of_a_sign_in_loop(): void
    {
        $text = $this->shareInvite();
        $user = $this->bobIs('Running', signedIn: true, started: true, tags: ['tag:openqda']);
        $r = Invites::accept($user->id, $text);
        $this->assertSame('needs_personal_account', $r['status']);
        $this->assertStringContainsString('Sign out', $r['message']);
        $this->assertSame([], Invites::pendingJoins());
    }

    public function test_another_network_without_a_key_needs_the_tailscale_invitation(): void
    {
        $this->on('alice');
        $project = $this->makeProject();
        Seeder::enable($project);
        $text = Invites::create($project, $project->creating_user_id, 'assistant', 'none')['text'];
        $this->tailnetName = 'bob-home.example';
        $user = $this->bobIs('Running', signedIn: true, started: true);
        $r = Invites::accept($user->id, $text);
        $this->assertSame('needs_network', $r['status']);
        $this->assertSame('lab.example', $r['target']);
    }

    public function test_a_key_never_replaces_a_saved_identity_without_asking(): void
    {
        $text = $this->keyInvite();
        $user = $this->bobIs('Stopped', signedIn: true, started: false);
        $r = Invites::accept($user->id, $text);
        $this->assertSame('needs_confirm', $r['status']);
        $this->assertNull($r['current'], 'the network of a paused computer is not known');
        Http::assertNotSent(fn ($req) => str_ends_with($req->url(), '/v1/tailscale/authkey'));

        $this->assertSame('waiting', Invites::accept($user->id, $text, true)['status']);
        Http::assertSent(fn ($req) => str_ends_with($req->url(), '/v1/tailscale/authkey'));
    }

    public function test_a_key_joins_a_computer_that_never_signed_in_at_once(): void
    {
        $text = $this->keyInvite();
        $user = $this->bobIs('NeedsLogin', signedIn: false, started: false);
        $this->assertSame('waiting', Invites::accept($user->id, $text)['status']);
        Http::assertSent(fn ($req) => str_ends_with($req->url(), '/v1/tailscale/authkey'));
    }

    public function test_one_account_at_a_time_joins_a_project_and_under_its_own_name(): void
    {
        $text = $this->shareInvite();
        $this->on('bob');
        User::factory()->create(['name' => 'First Account']);
        $user = $this->bobIs('Running', signedIn: true, started: true);
        $this->assertSame('needs_share', Invites::accept($user->id, $text)['status']);
        $this->assertSame('Bob Joiner', Invites::pendingJoins()[0]['invite']['name'], 'not the first account on this computer');

        $other = User::factory()->create(['name' => 'Carol']);
        try {
            Invites::accept($other->id, $text);
            $this->fail('a second account must not cancel the first one\'s join');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('Another account', $e->getMessage());
        }
        $this->assertCount(1, Invites::pendingJoins());
    }

    public function test_the_api_answers_with_the_reason(): void
    {
        $text = $this->shareInvite();
        $user = $this->bobIs('Starting', signedIn: true, started: true);
        $this->host($user)->postJson('/desktop/collab/join', ['invite' => $text])->assertOk()
            ->assertJsonPath('join.status', 'needs_connection')->assertJsonPath('join.reason', 'starting')
            ->assertJsonPath('tailscale.signed_in', true);
    }

    public function test_a_left_project_can_be_joined_again_once_the_old_copy_is_deleted(): void
    {
        $this->on('alice');
        $project = $this->makeProject();
        $book = Codebook::factory()->create(['project_id' => $project->id, 'creating_user_id' => $project->creating_user_id]);
        $code = Code::factory()->create(['codebook_id' => $book->id, 'name' => 'Trust']);
        $source = $this->textSource($project, 'We trusted the nurses.');
        Seeder::enable($project);
        ['project' => $bobProject] = $this->join('alice', $project, 'bob');
        $this->assertSame('Trust', DB::table('codes')->where('id', $code->id)->value('name'));

        // Bob stops collaborating; the copy stays as an ordinary project
        Seeder::leave(Project::find($bobProject));
        $this->on('alice');
        $text = Invites::create($project, $project->creating_user_id, 'assistant', 'none')['text'];
        $this->on('bob');
        $user = User::factory()->create();
        try {
            Invites::accept($user->id, $text);
            $this->fail('the earlier copy is still here');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('earlier copy', $e->getMessage());
        }

        // after deleting the old copy, the project arrives again, complete
        Project::find($bobProject)->delete();
        $this->assertSame('waiting', Invites::accept($user->id, $text)['status']);
        $join = Invites::pendingJoins()[0];
        $identity = NodeIdentity::fromSeed($this->nodes['bob']['seed']);
        $this->on('alice');
        $welcome = Invites::join(json_decode(json_encode(['node' => $identity->node, 'pub' => $identity->pub, 'name' => 'Bob',
            'addr' => '100.64.0.2', 'dns' => '', 'invite' => $join['invite']]), true));
        $this->on('bob');
        Invites::joined($join['id'], json_decode(json_encode($welcome), true));
        $this->sync('alice', 'bob');

        $again = Collab::projectId($join['project']);
        $this->assertNotNull($again);
        $this->assertNotSame($bobProject, $again);
        $this->assertSame('joined', DB::table('collab_joins')->where('id', $join['id'])->value('status'));
        $this->assertSame('Trust', DB::table('codes')->where('id', $code->id)->value('name'));
        $this->assertSame($again, (int) DB::table('sources')->where('id', $source)->value('project_id'));
        $this->assertSame(1, DB::table('collab_projects')->where('gid', $join['project'])->count());
    }
}
