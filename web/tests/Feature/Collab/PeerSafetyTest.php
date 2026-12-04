<?php

namespace Tests\Feature\Collab;

use App\Models\Code;
use App\Models\Codebook;
use App\Services\Collab\Blobs;
use App\Services\Collab\Collab;
use App\Services\Collab\IdMap;
use App\Services\Collab\OpLog;
use App\Services\Collab\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * A collaborator's laptop is trusted with the shared project only: what it
 * sends must never reach files outside the project's storage folder, rows of
 * other projects, or file types a program would run.
 */
class PeerSafetyTest extends CollabTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->addNode('alice', '100.64.0.1');
        $this->addNode('bob', '100.64.0.2');
    }

    /** A signed op made on $node by hand (what a modified OpenQDA could send). */
    private function forge(string $node, string $projectGid, string $tbl, string $row, array $fields): array
    {
        $this->on($node);

        return DB::transaction(fn () => OpLog::append($projectGid, $tbl, $row, 'put', $fields));
    }

    /** Alice's shared project with Bob as an Assistant. */
    private function sharedProject(): array
    {
        $this->on('alice');
        $project = $this->makeProject();
        $gid = Seeder::enable($project);
        ['user' => $bob] = $this->join('alice', $project, 'bob');
        $this->on('alice');
        $userGid = IdMap::ensureGid('users', $project->creating_user_id);

        return [$project, $gid, $userGid, $bob];
    }

    public function test_a_row_id_from_a_collaborator_never_becomes_a_path(): void
    {
        [$project, $gid, $userGid] = $this->sharedProject();
        $evil = '../../../../../cache/config';
        $this->forge('bob', $gid, 'sources', $evil, ['project_id' => $gid, 'name' => 'x', 'type' => 'text',
            'creating_user_id' => $userGid, '_file' => hash('sha256', '<?php echo 1;'), '_ext' => 'php']);

        $this->sync('bob', 'alice');

        $this->assertFalse(DB::table('collab_ops')->where('row_gid', $evil)->exists(), 'the op is not even stored');
        $this->assertFalse(DB::table('sources')->where('id', $evil)->exists());
        $this->assertNull(Blobs::sourcePath($project->id, $evil, 'php'));
        $this->assertNull(Blobs::sourcePath($project->id, 'not-a-uuid', 'txt'));
    }

    public function test_a_file_type_from_a_collaborator_is_stored_as_a_document_or_bin(): void
    {
        [$project, $gid, $userGid] = $this->sharedProject();
        $id = (string) Str::uuid();
        $content = '<?php echo "hello";';
        $this->forge('bob', $gid, 'sources', $id, ['project_id' => $gid, 'name' => 'Looks harmless', 'type' => 'text',
            'creating_user_id' => $userGid, '_file' => hash('sha256', $content), '_ext' => 'php']);

        $this->sync('bob', 'alice');
        $tmp = tempnam(sys_get_temp_dir(), 'blob');
        file_put_contents($tmp, $content);
        $this->assertSame(1, Blobs::place(hash('sha256', $content), $tmp));
        unlink($tmp);

        $path = DB::table('sources')->where('id', $id)->value('upload_path');
        $this->assertStringEndsWith("{$id}.bin", str_replace('\\', '/', $path));
        $this->assertSame(realpath(Blobs::dir($project->id)), realpath(dirname($path)));
    }

    public function test_a_collaborator_cannot_take_over_a_row_of_a_private_project(): void
    {
        [, $gid, $userGid] = $this->sharedProject();
        $this->on('alice');
        $private = $this->makeProject('Private diary');
        $secret = $this->textSource($private, 'My private notes');

        // Bob learned the id (for example from an earlier shared project) and claims the row
        $this->forge('bob', $gid, 'sources', $secret, ['project_id' => $gid, 'name' => 'Now mine', 'type' => 'text',
            'creating_user_id' => $userGid]);
        $this->sync('bob', 'alice');

        $row = DB::table('sources')->where('id', $secret)->first();
        $this->assertSame('Interview 1', $row->name);
        $this->assertSame($private->id, (int) $row->project_id, 'the source stays in the private project');
    }

    public function test_references_from_a_collaborator_stay_inside_the_shared_project(): void
    {
        [, $gid] = $this->sharedProject();
        $this->on('alice');
        $other = $this->makeProject('Other team');
        $book = Codebook::factory()->create(['project_id' => $other->id, 'creating_user_id' => $other->creating_user_id]);
        $code = Code::factory()->create(['codebook_id' => $book->id, 'name' => 'Untouched']);
        $otherGid = Seeder::enable($other);
        $this->flush();
        $bookGid = IdMap::gid('codebooks', $book->id);
        $this->assertNotNull($bookGid);

        // a new code in the shared project, pointing at the other project's codebook
        $planted = (string) Str::uuid();
        $this->forge('bob', $gid, 'codes', $planted, ['codebook_id' => $bookGid, 'name' => 'Planted']);
        // and an op of the shared project for a row of the other project
        $this->forge('bob', $gid, 'codes', $code->id, ['name' => 'Renamed']);
        $this->sync('bob', 'alice');

        $this->assertFalse(DB::table('codes')->where('id', $planted)->exists());
        $this->assertSame('Untouched', DB::table('codes')->where('id', $code->id)->value('name'));
        $this->assertFalse(DB::table('collab_ops')->where('project_gid', $gid)->where('row_gid', $code->id)->exists());
        $this->assertSame($otherGid, Collab::projectGid($other->id));
    }
}
