<?php

namespace Tests\Feature;

use App\Enums\DocumentType;
use App\Models\Document;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class VendorAccreditationAccessTest extends TestCase
{
    use RefreshDatabase;

    public function test_owners_and_approvers_can_edit_while_the_application_is_open(): void
    {
        Storage::fake(Document::DISK);

        foreach (['pending', 'rejected'] as $status) {
            foreach (['owner', 'approver'] as $orgRole) {
                $user = $this->vendorUser($status, $orgRole);

                $this->actingAs($user)->get(route('vendor.accreditation.company'))
                    ->assertOk()->assertDontSee('read-only');
                $this->actingAs($user)->get(route('vendor.accreditation.capability'))
                    ->assertOk()->assertDontSee('read-only');
                $this->actingAs($user)->post(route('vendor.accreditation.documents.upload'), $this->upload())
                    ->assertRedirect(route('vendor.accreditation.documents'));
            }
        }
    }

    public function test_a_locked_application_can_be_viewed_but_not_edited(): void
    {
        Storage::fake(Document::DISK);

        foreach (['under_review', 'accredited'] as $status) {
            foreach (['owner', 'approver'] as $orgRole) {
                $user = $this->vendorUser($status, $orgRole);
                $case = "{$status}/{$orgRole}";

                // Opening the pages works, and says they are read-only.
                foreach (['company', 'capability'] as $page) {
                    $this->actingAs($user)->get(route("vendor.accreditation.{$page}"))
                        ->assertOk()
                        ->assertSee('read-only');
                }

                // Saving is refused with an explanation, and changes nothing.
                $this->actingAs($user)->put(route('vendor.accreditation.company.save'), ['representative_name' => 'Changed'])
                    ->assertRedirect(route('vendor.accreditation.show'));
                $this->assertStringContainsString('cannot be edited', (string) session('warning'), $case);

                $this->actingAs($user)->put(route('vendor.accreditation.capability.save'), ['years_in_industry' => 99])
                    ->assertRedirect(route('vendor.accreditation.show'));

                $this->actingAs($user)->post(route('vendor.accreditation.documents.upload'), $this->upload())
                    ->assertRedirect(route('vendor.accreditation.show'));
            }
        }

        $this->assertSame(0, DB::table('vendors')->whereNotNull('representative_name')->count());
        $this->assertSame(0, DB::table('vendors')->whereNotNull('years_in_industry')->count());
        $this->assertSame(0, DB::table('documents')->count());
        $this->assertSame([], Storage::disk(Document::DISK)->allFiles());
    }

    public function test_only_owners_and_approvers_may_edit_and_others_are_told_so(): void
    {
        foreach (['requester', 'viewer'] as $orgRole) {
            $user = $this->vendorUser('pending', $orgRole);

            foreach (['company', 'capability'] as $page) {
                $this->actingAs($user)->get(route("vendor.accreditation.{$page}"))
                    ->assertOk()
                    ->assertSee('read-only');
            }

            $this->actingAs($user)->put(route('vendor.accreditation.company.save'), ['representative_name' => 'Changed'])
                ->assertRedirect(route('vendor.accreditation.show'));
            $this->assertStringContainsString('owner or an approver', (string) session('warning'), $orgRole);
        }

        $this->assertSame(0, DB::table('vendors')->whereNotNull('representative_name')->count());
    }

    public function test_every_member_can_still_read_the_overview_and_the_documents_page(): void
    {
        foreach (['pending', 'under_review', 'accredited', 'rejected'] as $status) {
            foreach (['owner', 'approver', 'requester', 'viewer'] as $orgRole) {
                $user = $this->vendorUser($status, $orgRole);

                $this->actingAs($user)->get(route('vendor.accreditation.show'))->assertOk();
                $this->actingAs($user)->get(route('vendor.accreditation.documents'))->assertOk();
            }
        }
    }

    public function test_a_vendor_user_without_a_vendor_company_is_still_refused(): void
    {
        $user = User::factory()->create();
        DB::table('users')->where('id', $user->id)->update(['role' => 'vendor']);

        $this->actingAs($user->refresh())->get(route('vendor.accreditation.company'))->assertForbidden();
    }

    // ---- Fixtures --------------------------------------------------------

    private function upload(): array
    {
        return [
            'type' => DocumentType::vendorChecklist()[0]['type']->value,
            'file' => UploadedFile::fake()->create('permit.pdf', 10, 'application/pdf'),
        ];
    }

    private function vendorUser(string $status, string $orgRole): User
    {
        $user = User::factory()->create();
        DB::table('users')->where('id', $user->id)->update(['role' => 'vendor']);

        $orgId = DB::table('organizations')->insertGetId([
            'type' => 'vendor',
            'legal_name' => 'Access Test Vendor '.uniqid().' Inc.',
            'email' => 'vendor@example.test',
        ]);
        DB::table('vendors')->insert([
            'organization_id' => $orgId,
            'accreditation_status' => $status,
        ]);
        DB::table('organization_user')->insert([
            'organization_id' => $orgId,
            'user_id' => $user->id,
            'org_role' => $orgRole,
        ]);

        return $user->refresh();
    }
}