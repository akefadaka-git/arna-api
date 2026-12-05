<?php
declare(strict_types=1);
namespace MaaleArna\Arna\Core\Domains\Governance\Tests\Feature;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\DB;
use MaaleArna\Arna\Core\Domains\Governance\Services\GovernanceElectionManualBallotService;
use MaaleArna\Arna\Core\Tenancy\Models\Tenant;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Tests\TestCase;
final class GovernanceElectionManualBallotTest extends TestCase {
 use RefreshDatabase;
 protected function setUp(): void { if(getenv('ARNA_MIGRATIONS_PRELOADED')==='true') RefreshDatabaseState::$migrated=true; parent::setUp(); }
 private function user(int $tenantId,string $name): int {
  $id=(int)DB::table('users')->insertGetId(['first_name_en'=>$name,'father_name_en'=>'Ballot','email'=>strtolower($name).'-'.uniqid().'@example.test','password'=>bcrypt('unused-test-password'),'locale'=>'am','is_active'=>true,'default_tenant_id'=>$tenantId,'created_at'=>now(),'updated_at'=>now()]);
  DB::table('tenant_memberships')->insert(['tenant_id'=>$tenantId,'user_id'=>$id,'created_at'=>now(),'updated_at'=>now()]);
  return $id;
 }
 private function election(int $tenantId): int {
  return (int)DB::table('governance_elections')->insertGetId(['tenant_id'=>$tenantId,'code'=>'MANUAL-'.strtoupper(substr(uniqid(),-8)),'election_scope'=>'board','election_type'=>'board','governance_model'=>'share_company','electorate_basis'=>'shareholders_on_record_date','vote_weight_basis'=>'eligible_shares','ballot_secrecy'=>'secret','status'=>'authorized','timezone'=>'Africa/Addis_Ababa','version'=>1,'created_at'=>now(),'updated_at'=>now()]);
 }
 private function authorize(int $tenantId,int $electionId,int $recorder,int $reviewer,int $verifier): void {
  $evidence=(int)DB::table('governance_election_authority_evidence')->insertGetId(['tenant_id'=>$tenantId,'election_id'=>$electionId,'instrument_type'=>'general_assembly_resolution','instrument_reference'=>'TEST-AUTHORITY','document_id'=>1,'storage_reference'=>'test-fixture:authority','content_sha256'=>str_repeat('a',64),'status'=>'verified','recorded_by'=>$recorder,'reviewed_by'=>$reviewer,'reviewed_at'=>now(),'review_reason'=>'Independent review','verified_by'=>$verifier,'verified_at'=>now(),'verification_reason'=>'Independent verification','created_at'=>now(),'updated_at'=>now()]);
  DB::table('governance_elections')->where('id',$electionId)->update(['authority_evidence_id'=>$evidence,'authority_verified_by'=>$verifier,'authority_verified_at'=>now(),'updated_at'=>now()]);
 }
 public function test_serial_allocation_issue_return_spoil_and_replacement_append_custody_events(): void {
  $tenant=Tenant::query()->create(['name_am'=>'የቦሎት ሙከራ','name_en'=>'Ballot test','slug'=>'manual-ballot-'.uniqid(),'domain'=>'manual-ballot-'.uniqid().'.example.test','is_active'=>true]);
  $recorder=$this->user((int)$tenant->id,'Recorder'); $reviewer=$this->user((int)$tenant->id,'Reviewer'); $verifier=$this->user((int)$tenant->id,'Verifier');
  $election=$this->election((int)$tenant->id); $this->authorize((int)$tenant->id,$election,$recorder,$reviewer,$verifier);
  $service=app(GovernanceElectionManualBallotService::class);
  $allocation=$service->allocate((int)$tenant->id,$election,'AGM',2,$recorder);
  self::assertSame(['AGM-000001','AGM-000002'],array_column($allocation['allocated'],'ballot_serial'));
  $ballot=(int)$allocation['allocated'][0]['id'];
  $service->issue((int)$tenant->id,$election,$ballot,'ADDIS-01',$recorder,$recorder);
  $service->returnUnused((int)$tenant->id,$election,$ballot,'Unused stock returned sealed',$recorder);
  $service->issue((int)$tenant->id,$election,$ballot,'ADDIS-01',$recorder,$recorder);
  $service->spoil((int)$tenant->id,$election,$ballot,'Printing defect observed by teller',$recorder);
  $replacement=$service->replace((int)$tenant->id,$election,$ballot,'ADDIS-01',$recorder,$recorder,'Replacement approved by custody lead');
  self::assertSame('AGM-000003',$replacement['replacement_serial']);
  self::assertDatabaseHas('governance_election_manual_ballots',['id'=>$ballot,'status'=>'spoiled','spoiled_reason'=>'Printing defect observed by teller']);
  self::assertDatabaseHas('governance_election_manual_ballots',['id'=>$replacement['replacement_ballot_id'],'status'=>'issued','replacement_for_ballot_id'=>$ballot]);
  self::assertSame(8,DB::table('governance_election_manual_ballot_custody_events')->where('tenant_id',$tenant->id)->where('election_id',$election)->count());
  self::assertDatabaseHas('governance_election_manual_ballot_custody_events',['ballot_id'=>$ballot,'event_type'=>'replacement_issued','replacement_ballot_id'=>$replacement['replacement_ballot_id']]);
  self::assertDatabaseHas('governance_election_manual_ballot_custody_events',['ballot_id'=>$replacement['replacement_ballot_id'],'event_type'=>'replacement_allocated']);
  try { $service->replace((int)$tenant->id,$election,$ballot,'ADDIS-01',$recorder,$recorder,'Duplicate replacement attempt'); self::fail('A spoiled ballot must not receive a second replacement.'); }
  catch(ConflictHttpException $exception) { self::assertStringContainsString('already been issued',$exception->getMessage()); }
  self::assertFalse(\Illuminate\Support\Facades\Schema::hasColumn('governance_election_manual_ballots','ballot_choice'));
 }
 public function test_physical_custody_fails_closed_without_independently_verified_authority(): void {
  $tenant=Tenant::query()->create(['name_am'=>'የተቆለፈ ሙከራ','name_en'=>'Blocked ballot test','slug'=>'blocked-ballot-'.uniqid(),'domain'=>'blocked-ballot-'.uniqid().'.example.test','is_active'=>true]);
  $actor=$this->user((int)$tenant->id,'Blocked'); $election=$this->election((int)$tenant->id); $service=app(GovernanceElectionManualBallotService::class);
  $ballot=(int)$service->allocate((int)$tenant->id,$election,'LOCK',1,$actor)['allocated'][0]['id'];
  try { $service->issue((int)$tenant->id,$election,$ballot,'STATION-01',$actor,$actor); self::fail('Custody must remain blocked without independently verified election authority.'); }
  catch(ConflictHttpException $e) { self::assertStringContainsString('blocked until election authority',$e->getMessage()); }
  self::assertDatabaseHas('governance_election_manual_ballots',['id'=>$ballot,'status'=>'available']);
  self::assertDatabaseMissing('governance_election_manual_ballot_custody_events',['ballot_id'=>$ballot,'event_type'=>'issued']);
 }
}