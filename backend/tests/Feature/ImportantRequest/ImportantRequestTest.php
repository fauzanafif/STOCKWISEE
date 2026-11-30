<?php

namespace Tests\Feature\ImportantRequest;

use App\Models\ImportantRequest;
use App\Models\User;
use Database\Seeders\RbacSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** Important Request, like a Classroom assignment: assigned → handed in (on time / late) → approved (done) or returned for revision. */
class ImportantRequestTest extends TestCase
{
    use RefreshDatabase;

    protected $seed = true;

    protected $seeder = RbacSeeder::class;

    private User $boss;

    private User $finance;

    private User $gudang;

    private User $other;

    private const PDF = "%PDF-1.4\n1 0 obj << /Type /Catalog >> endobj\ntrailer << /Root 1 0 R >>\n%%EOF\n";

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->other = $this->actingAsRole('karyawan', ['name' => 'ORANG LAIN', 'username' => 'lain']);
        $this->gudang = $this->actingAsRole('admin_gudang', ['name' => 'ADMIN GUDANG', 'username' => 'gudang1']);
        $this->finance = $this->actingAsRole('karyawan', ['name' => 'FINANCE', 'username' => 'finance1']);
        $this->boss = $this->actingAsRole('direktur', ['name' => 'PAK DIREKTUR', 'username' => 'direktur1']);
    }

    private function as(User $u): static
    {
        app('auth')->forgetGuards();

        return $this->actingAs($u, 'sanctum');
    }

    /** a file uploaded in chunks → its token */
    private function upload(string $name, string $bytes, int $chunk = 16): string
    {
        $token = $this->postJson('/api/important-request-uploads', ['name' => $name, 'size' => strlen($bytes)])->assertCreated()->json('data.token');
        for ($o = 0; $o < strlen($bytes); $o += $chunk) {
            $this->call('POST', "/api/important-request-uploads/{$token}?offset={$o}", [], [], [], ['CONTENT_TYPE' => 'application/octet-stream', 'HTTP_ACCEPT' => 'application/json'], substr($bytes, $o, $chunk))->assertOk();
        }

        return $token;
    }

    private function create(array $extra = []): array
    {
        $this->as($this->boss);

        return $this->postJson('/api/important-requests', $extra + [
            'title' => 'Perbaiki formula penjualan Oktober', 'description' => 'Periksa formula sheet Oktober, pastikan total sesuai.',
            'priority' => 'HIGH', 'deadline' => now()->addDays(3)->toDateTimeString(), 'assignee_ids' => [$this->finance->id, $this->gudang->id],
        ])->assertCreated()->json('data');
    }

    private function submission(int $id): \App\Models\ImportantRequestSubmission
    {
        return ImportantRequest::find($id)->submissions()->where('status', 'MENUNGGU_REVIEW')->latest('id')->firstOrFail();
    }

    public function test_assign_hand_in_return_hand_in_again_approve_done_with_files_and_discussion(): void
    {
        $this->as($this->boss);
        // files: checked by extension, real content and size
        $this->postJson('/api/important-request-uploads', ['name' => 'virus.exe', 'size' => 10])->assertStatus(422);
        $this->postJson('/api/important-request-uploads', ['name' => 'besar.pdf', 'size' => 21 * 1024 * 1024])->assertStatus(422);
        $fake = $this->upload('palsu.pdf', '<html><script>alert(1)</script></html>');
        $this->postJson('/api/important-requests', ['title' => 'x', 'description' => 'y', 'attachments' => [$fake]])->assertStatus(422)->assertJsonValidationErrors('attachments');
        $this->postJson('/api/important-requests', ['title' => 'x', 'description' => 'y', 'assignee_ids' => [$this->boss->id]])->assertStatus(422)->assertJsonValidationErrors('assignee_ids');

        $draft = $this->create(['attachments' => [$this->upload('referensi.pdf', self::PDF)]]);
        $id = $draft['id'];
        $this->assertSame(['DRAFT', 1, true], [$draft['status'], count($draft['attachments']), $draft['requires_approval']]);
        $this->assertMatchesRegularExpression('#^IMP/[IVX]+/\d{2}/001$#', $draft['number']);
        $this->as($this->finance)->getJson("/api/important-requests/{$id}")->assertForbidden(); // a draft is only its maker's

        $this->as($this->boss)->postJson("/api/important-requests/{$id}/send")->assertOk()->assertJsonPath('data.status', 'DITUGASKAN');
        $this->assertSame(1, DB::table('notifications')->where('notifiable_id', $this->finance->id)->count(), 'the recipient is told');
        $file = $draft['attachments'][0]['id'];
        $this->as($this->other)->getJson("/api/important-requests/{$id}")->assertForbidden();
        $this->get("/api/important-requests/{$id}/attachments/{$file}")->assertForbidden();
        $this->as($this->finance)->get("/api/important-requests/{$id}/attachments/{$file}")->assertOk();
        $this->getJson('/api/important-requests/summary')->assertJsonPath('data.action.to_do', 1);

        // the old steps are gone; handing in needs a note or a file
        $this->postJson("/api/important-requests/{$id}/act", ['action' => 'confirm'])->assertStatus(422);
        $this->postJson("/api/important-requests/{$id}/act", ['action' => 'submit'])->assertStatus(422)->assertJsonValidationErrors('attachments');

        // discussion: comment, reply (one level), @mention, edit own only
        $c = $this->postJson("/api/important-requests/{$id}/comments", ['body' => 'Baik Pak, ada data tidak sesuai. @direktur1'])->assertCreated()->json('data.id');
        $this->as($this->boss);
        $r1 = $this->postJson("/api/important-requests/{$id}/comments", ['body' => 'Perbaiki sesuai referensi.', 'parent_id' => $c])->assertCreated()->json('data.id');
        $this->as($this->finance)->postJson("/api/important-requests/{$id}/comments", ['body' => 'Siap.', 'parent_id' => $r1])->assertCreated();
        $this->assertCount(2, collect($this->getJson("/api/important-requests/{$id}/comments")->json('data'))->firstWhere('id', $c)['replies']);
        $this->assertTrue(DB::table('notifications')->where('notifiable_id', $this->boss->id)->where('data', 'like', '%menyebut Anda%')->exists());
        $this->putJson("/api/important-requests/{$id}/comments/{$c}", ['body' => 'Baik Pak (diperbarui).'])->assertOk();
        $this->putJson("/api/important-requests/{$id}/comments/{$r1}", ['body' => 'hack'])->assertForbidden();

        // hand in before the deadline: "Diserahkan"; withdraw it, hand in again
        $this->postJson("/api/important-requests/{$id}/act", ['action' => 'submit', 'note' => 'v1', 'attachments' => [$this->upload('hasil.pdf', self::PDF)]])
            ->assertOk()->assertJsonPath('data.me.assignee.status', 'DISERAHKAN')->assertJsonPath('data.status', 'MENUNGGU_REVIEW');
        $this->postJson("/api/important-requests/{$id}/act", ['action' => 'unsubmit'])->assertOk()->assertJsonPath('data.me.assignee.status', 'DITUGASKAN');
        $this->postJson("/api/important-requests/{$id}/act", ['action' => 'submit', 'note' => 'Sudah diperbaiki'])->assertOk();
        $sub = $this->submission($id);
        $this->postJson("/api/important-requests/{$id}/submissions/{$sub->id}/review", ['approve' => true])->assertForbidden(); // never one's own

        // returned for revision (a reason), handed in again, approved: that part is done
        $this->as($this->boss);
        $this->getJson('/api/important-requests?scope=review')->assertJsonCount(1, 'data');
        // the reviewer opening it: On Review — the recipient can no longer withdraw it
        $this->getJson("/api/important-requests/{$id}")->assertJsonPath('data.status_label', 'On Review');
        $this->as($this->finance)->getJson("/api/important-requests/{$id}")->assertJsonPath('data.me.assignee.status', 'ON_REVIEW')->assertJsonPath('data.me.assignee.status_label', 'On Review');
        $this->postJson("/api/important-requests/{$id}/act", ['action' => 'unsubmit'])->assertStatus(422);
        $this->as($this->boss);
        $this->postJson("/api/important-requests/{$id}/submissions/{$sub->id}/review", ['approve' => false, 'note' => 'Total November ikut berubah'])->assertOk()->assertJsonPath('data.status', 'DITUGASKAN');
        $this->as($this->finance)->getJson("/api/important-requests/{$id}")->assertJsonPath('data.me.assignee.status', 'REVISI');
        $this->postJson("/api/important-requests/{$id}/act", ['action' => 'submit', 'attachments' => [$this->upload('hasil-v2.pdf', self::PDF)]])->assertOk();
        $sub2 = $this->submission($id);
        $this->assertSame([2, 'REVISION'], [$sub2->round, $sub2->attachments()->sole()->kind]);
        $this->as($this->boss)->postJson("/api/important-requests/{$id}/submissions/{$sub2->id}/review", ['approve' => true])->assertOk();
        // not done until every recipient's part is approved
        $this->assertSame('DITUGASKAN', ImportantRequest::find($id)->status);

        // admin gudang hands in after the deadline: "Diserahkan terlambat"
        ImportantRequest::whereKey($id)->update(['deadline' => now()->subHour()]);
        $this->as($this->boss)->getJson('/api/important-requests/summary')->assertJsonPath('data.stats.overdue', 1);
        $this->as($this->gudang)->postJson("/api/important-requests/{$id}/act", ['action' => 'submit', 'note' => 'Data stok sudah dicek'])
            ->assertOk()->assertJsonPath('data.me.assignee.status', 'DISERAHKAN_TERLAMBAT');
        $this->as($this->boss)->getJson('/api/important-requests/summary')->assertJsonPath('data.stats.overdue', 0); // everything handed in
        $last = $this->submission($id);
        $this->postJson("/api/important-requests/{$id}/submissions/{$last->id}/review", ['approve' => true])->assertOk()->assertJsonPath('data.status', 'SELESAI');
        $this->as($this->finance)->postJson("/api/important-requests/{$id}/act", ['action' => 'submit', 'note' => 'x'])->assertStatus(422);
        $this->getJson('/api/important-requests?scope=done')->assertJsonCount(1, 'data');
        // approved = the forum is closed: still readable, no new comment / reply / edit
        $this->getJson("/api/important-requests/{$id}")->assertJsonPath('data.me.can_comment', false)->assertJsonPath('data.me.discussion_closed', true);
        $this->postJson("/api/important-requests/{$id}/comments", ['body' => 'masih bisa?'])->assertStatus(422);
        $this->getJson("/api/important-requests/{$id}/comments")->assertOk()->assertJsonPath('data.0.can_edit', false);

        $actions = ImportantRequest::find($id)->activities()->pluck('action')->all();
        foreach (['CREATED', 'SENT', 'COMMENTED', 'REPLIED', 'COMMENT_EDITED', 'SUBMITTED', 'UNSUBMITTED', 'REVISION_REQUESTED', 'APPROVED', 'COMPLETED'] as $a) {
            $this->assertContains($a, $actions);
        }
        // reopened by its creator, with a reason: back to revision
        $this->as($this->boss)->postJson("/api/important-requests/{$id}/reopen", ['reason' => 'Ada sheet Desember'])->assertOk()->assertJsonPath('data.status', 'DITUGASKAN');
    }

    public function test_a_cancelled_request_keeps_its_closed_forum_readable_from_the_done_list(): void
    {
        $draft = $this->create(['title' => 'Masih draf'])['id'];
        $id = $this->create()['id'];
        $this->postJson("/api/important-requests/{$id}/send")->assertOk();
        $this->as($this->finance)->postJson("/api/important-requests/{$id}/comments", ['body' => 'Sudah saya mulai.'])->assertCreated();
        $this->as($this->boss)->postJson("/api/important-requests/{$id}/cancel", ['reason' => 'Tidak jadi'])->assertOk();
        $this->assertSame([$id], collect($this->getJson('/api/important-requests?scope=done')->assertOk()->json('data'))->pluck('id')->all(), "draft {$draft} is not done");

        $this->as($this->finance);
        $this->assertContains($id, collect($this->getJson('/api/important-requests?scope=done')->assertOk()->json('data'))->pluck('id')->all());
        $this->getJson("/api/important-requests/{$id}")->assertJsonPath('data.me.can_comment', false)->assertJsonPath('data.me.discussion_closed', true);
        $this->getJson("/api/important-requests/{$id}/comments")->assertOk()->assertJsonPath('data.0.body', 'Sudah saya mulai.')->assertJsonPath('data.0.can_edit', false);
        $this->assertContains('CANCELLED', collect($this->getJson("/api/important-requests/{$id}/activities")->assertOk()->json('data'))->pluck('action')->all());
        $this->postJson("/api/important-requests/{$id}/comments", ['body' => 'masih bisa?'])->assertStatus(422);
    }

    public function test_my_tasks_split_like_classroom_assigned_missing_handed_in(): void
    {
        $soon = $this->create()['id'];
        $late = $this->create(['title' => 'Laporan kemarin'])['id'];
        $this->postJson("/api/important-requests/{$soon}/send")->assertOk();
        $this->postJson("/api/important-requests/{$late}/send")->assertOk();
        ImportantRequest::whereKey($late)->update(['deadline' => now()->subDay()]);
        $part = fn (string $p) => collect($this->getJson("/api/important-requests?scope=tasks&part={$p}")->assertOk()->json('data'))->pluck('id')->sort()->values()->all();
        $both = collect([$soon, $late])->sort()->values()->all();

        // "Ditugaskan" holds every task still to hand in, the late one too; "Terlambat" only the late one
        $this->as($this->finance);
        $this->assertSame([$both, [$late], []], [$part('todo'), $part('late'), $part('handed')]);
        $this->postJson("/api/important-requests/{$late}/act", ['action' => 'submit', 'note' => 'terlambat, maaf'])->assertOk();
        $this->assertSame([[$soon], [], [$late]], [$part('todo'), $part('late'), $part('handed')]);
        // another recipient's own part is theirs
        $this->as($this->gudang);
        $this->assertSame([$both, [$late], []], [$part('todo'), $part('late'), $part('handed')]);
    }

    public function test_deadline_late_reminders_cancel_analytics_and_who_may_create(): void
    {
        $r = $this->create(['send' => true]);
        $id = $r['id'];
        // only its creator changes the deadline, with a reason
        $this->as($this->finance)->postJson("/api/important-requests/{$id}/deadline", ['deadline' => now()->addDays(7), 'reason' => 'x'])->assertForbidden();
        $this->as($this->boss)->postJson("/api/important-requests/{$id}/deadline", ['deadline' => now()->addDays(7)->toDateTimeString()])->assertStatus(422);
        $this->postJson("/api/important-requests/{$id}/deadline", ['deadline' => now()->addDays(7)->toDateTimeString(), 'reason' => 'Menunggu file sumber'])->assertOk();

        // late: an indicator, the status stays; reminded once
        ImportantRequest::whereKey($id)->update(['deadline' => now()->subHour()]);
        $this->getJson('/api/important-requests/summary')->assertOk()->assertJsonPath('data.stats.overdue', 1);
        $this->getJson('/api/important-requests/summary');
        $this->assertSame(1, ImportantRequest::find($id)->activities()->where('action', 'OVERDUE')->count(), 'told once');
        $this->getJson("/api/important-requests/{$id}")->assertJsonPath('data.assignees.0.late', true)->assertJsonPath('data.status', 'DITUGASKAN');

        $this->postJson("/api/important-requests/{$id}/cancel", [])->assertStatus(422);
        $this->postJson("/api/important-requests/{$id}/cancel", ['reason' => 'Tidak jadi'])->assertOk()->assertJsonPath('data.status', 'DIBATALKAN');
        $this->as($this->finance)->postJson("/api/important-requests/{$id}/act", ['action' => 'submit', 'note' => 'x'])->assertStatus(422);

        $this->getJson('/api/important-requests/analytics')->assertForbidden();
        $this->as($this->boss)->getJson('/api/important-requests/analytics')->assertOk()->assertJsonStructure(['data' => ['completion_rate', 'by_divisi', 'workload', 'trend']]);
        $this->as($this->finance)->postJson('/api/important-requests', ['title' => 'x', 'description' => 'y'])->assertForbidden();
    }

    public function test_a_discussion_shows_on_every_line_of_its_document(): void
    {
        $row = fn (string $code) => DB::table('ppb')->insertGetId(['no_ppb' => 'PPB/DISC/1', 'tgl_ppb' => now()->toDateString(), 'kode_barang' => $code, 'deskripsi_barang' => $code, 'kuantitas' => 1, 'created_at' => now(), 'updated_at' => now()]);
        [$first, $second] = [$row('A'), $row('B')];
        $this->as($this->boss);
        $made = $this->postJson('/api/important-requests', ['title' => 'Bahas PPB', 'description' => 'x', 'ref_type' => 'purchase_request', 'ref_id' => $second])->assertCreated()->json('data');
        $this->assertSame($first, $made['ref']['id']);
        foreach ([$first, $second] as $id) {
            $this->assertSame([$made['id']], array_column($this->getJson("/api/important-requests/by-document?type=purchase_request&id={$id}")->assertOk()->json('data'), 'id'));
        }
    }

    public function test_any_transaction_can_be_taken_to_a_discussion_and_the_document_lists_its_topics(): void
    {
        $po = DB::table('purchase_orders')->insertGetId(['number' => 'PO/PPB/26/XI/077', 'status' => 'DRAFT', 'date' => now()->toDateString(), 'created_at' => now(), 'updated_at' => now()]);
        // Gudang may start a topic now; it cannot point one at a PO it may not open (no po.view)
        $this->as($this->gudang);
        $this->postJson('/api/important-requests', ['title' => 'Stok rak A', 'description' => 'Selisih stok'])->assertCreated();
        $this->postJson('/api/important-requests', ['title' => 'Bahas PO 077', 'description' => 'x', 'ref_type' => 'purchase_order', 'ref_id' => $po])->assertForbidden();
        // the Direktur takes the PO to a discussion with Gudang
        $this->as($this->boss);
        $made = $this->postJson('/api/important-requests', ['title' => 'Bahas PO 077', 'description' => 'Harga naik, perlu cek', 'ref_type' => 'purchase_order', 'ref_id' => $po,
            'assignee_ids' => [$this->gudang->id], 'deadline' => now()->addDay()->toIso8601String()])->assertCreated()->json('data');
        $this->assertSame(['type' => 'purchase_order', 'id' => $po, 'number' => 'PO/PPB/26/XI/077', 'label' => 'Purchase Order'], $made['ref']);
        $this->assertSame([$made['id']], array_column($this->getJson("/api/important-requests/by-document?type=purchase_order&id={$po}")->assertOk()->json('data'), 'id'));

        // a document that does not exist is refused
        $this->postJson('/api/important-requests', ['title' => 'x', 'description' => 'y', 'ref_type' => 'purchase_order', 'ref_id' => 999999])->assertNotFound();
        // a topic about nothing in particular still works
        $this->postJson('/api/important-requests', ['title' => 'Rapat bulanan', 'description' => 'Agenda'])->assertCreated()->assertJsonPath('data.ref', null);
        // who may not see a topic does not see it listed on the document
        $this->as($this->other);
        $this->getJson("/api/important-requests/by-document?type=purchase_order&id={$po}")->assertOk()->assertJsonCount(0, 'data');
    }
}
