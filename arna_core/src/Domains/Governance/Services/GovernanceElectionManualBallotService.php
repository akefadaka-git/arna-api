<?php
declare(strict_types=1);
namespace MaaleArna\Arna\Core\Domains\Governance\Services;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
final class GovernanceElectionManualBallotService {
 public function list(int $tenantId,int $electionId): array {
  $this->election($tenantId,$electionId);
  $rows=DB::table('governance_election_manual_ballots')->where('tenant_id',$tenantId)->where('election_id',$electionId)->orderBy('ballot_serial')->get();
  $rows->each(function($b) use($tenantId){$b->custody_events=DB::table('governance_election_manual_ballot_custody_events')->where('tenant_id',$tenantId)->where('ballot_id',$b->id)->orderBy('id')->get();});
  return ['ballots'=>$rows,'online_voting'=>'disabled'];
 }
 public function allocate(int $tenantId,int $electionId,string $prefix,int $quantity,int $actorId): array {
  $prefix=strtoupper(trim($prefix));
  if(!preg_match('/^[A-Z0-9][A-Z0-9-]{0,15}$/',$prefix)||$quantity<1||$quantity>5000) throw new \InvalidArgumentException('A valid serial prefix and quantity from 1 to 5000 are required.');
  return DB::transaction(function() use($tenantId,$electionId,$prefix,$quantity,$actorId){
   $e=$this->election($tenantId,$electionId,true);
   if(in_array($e->status,['cancelled','archived'],true)) throw new ConflictHttpException('Cannot allocate stock to a cancelled or archived election.');
   $last=(int)DB::table('governance_election_manual_ballots')->where('tenant_id',$tenantId)->where('election_id',$electionId)->where('serial_prefix',$prefix)->max('serial_sequence');
   $created=[];
   for($i=1;$i<=$quantity;$i++){
    $seq=$last+$i; $serial=$prefix.'-'.str_pad((string)$seq,6,'0',STR_PAD_LEFT);
    $bid=(int)DB::table('governance_election_manual_ballots')->insertGetId(['tenant_id'=>$tenantId,'election_id'=>$electionId,'serial_prefix'=>$prefix,'serial_sequence'=>$seq,'ballot_serial'=>$serial,'status'=>'available','created_by'=>$actorId,'created_at'=>now(),'updated_at'=>now()]);
    $this->event($tenantId,$electionId,$bid,'allocated',null,'available',null,null,$actorId);
    $created[]=['id'=>$bid,'ballot_serial'=>$serial,'status'=>'available'];
   }
   return ['allocated'=>$created,'count'=>count($created)];
  },3);
 }
 public function issue(int $tenantId,int $electionId,int $ballotId,string $station,int $custodianId,int $actorId): array {
  return DB::transaction(function() use($tenantId,$electionId,$ballotId,$station,$custodianId,$actorId){
   $this->assertAuthority($tenantId,$electionId); $this->assertCustodian($tenantId,$custodianId); $b=$this->ballot($tenantId,$electionId,$ballotId,true);
   if(!in_array($b->status,['available','returned_unused'],true)) throw new ConflictHttpException('Only available or returned-unused ballots can be issued.');
   $from=$b->status;
   DB::table('governance_election_manual_ballots')->where('id',$ballotId)->update(['status'=>'issued','polling_station_code'=>$station,'current_custodian_id'=>$custodianId,'issued_at'=>now(),'returned_at'=>null,'updated_at'=>now()]);
   $this->event($tenantId,$electionId,$ballotId,'issued',$from,'issued',$station,$custodianId,$actorId,null,null,$b->current_custodian_id);
   return ['ballot_id'=>$ballotId,'status'=>'issued'];
  },3);
 }
 public function returnUnused(int $tenantId,int $electionId,int $ballotId,string $reason,int $actorId): array {
  return DB::transaction(function() use($tenantId,$electionId,$ballotId,$reason,$actorId){
   $b=$this->ballot($tenantId,$electionId,$ballotId,true); if($b->status!=='issued') throw new ConflictHttpException('Only an issued ballot can be returned unused.');
   DB::table('governance_election_manual_ballots')->where('id',$ballotId)->update(['status'=>'returned_unused','current_custodian_id'=>null,'returned_at'=>now(),'updated_at'=>now()]);
   $this->event($tenantId,$electionId,$ballotId,'returned_unused','issued','returned_unused',$b->polling_station_code,null,$actorId,$reason,null,$b->current_custodian_id);
   return ['ballot_id'=>$ballotId,'status'=>'returned_unused'];
  },3);
 }
 public function spoil(int $tenantId,int $electionId,int $ballotId,string $reason,int $actorId): array {
  return DB::transaction(function() use($tenantId,$electionId,$ballotId,$reason,$actorId){
   $b=$this->ballot($tenantId,$electionId,$ballotId,true); if($b->status!=='issued') throw new ConflictHttpException('Only an issued ballot can be spoiled.');
   DB::table('governance_election_manual_ballots')->where('id',$ballotId)->update(['status'=>'spoiled','spoiled_at'=>now(),'spoiled_reason'=>$reason,'current_custodian_id'=>null,'updated_at'=>now()]);
   $this->event($tenantId,$electionId,$ballotId,'spoiled','issued','spoiled',$b->polling_station_code,null,$actorId,$reason,null,$b->current_custodian_id);
   return ['ballot_id'=>$ballotId,'status'=>'spoiled'];
  },3);
 }
 public function replace(int $tenantId,int $electionId,int $spoiledId,string $station,int $custodianId,int $actorId,string $reason): array {
  return DB::transaction(function() use($tenantId,$electionId,$spoiledId,$station,$custodianId,$actorId,$reason){
   $this->assertAuthority($tenantId,$electionId); $this->assertCustodian($tenantId,$custodianId); $old=$this->ballot($tenantId,$electionId,$spoiledId,true);
   if(DB::table('governance_election_manual_ballots')->where('replacement_for_ballot_id',$spoiledId)->exists()) throw new ConflictHttpException('A replacement ballot has already been issued for this spoiled ballot.');
   if($old->status!=='spoiled') throw new ConflictHttpException('Replacement is permitted only for a spoiled ballot.');
   $last=(int)DB::table('governance_election_manual_ballots')->where('tenant_id',$tenantId)->where('election_id',$electionId)->where('serial_prefix',$old->serial_prefix)->max('serial_sequence');
   $seq=$last+1; $serial=$old->serial_prefix.'-'.str_pad((string)$seq,6,'0',STR_PAD_LEFT);
   $new=(int)DB::table('governance_election_manual_ballots')->insertGetId(['tenant_id'=>$tenantId,'election_id'=>$electionId,'serial_prefix'=>$old->serial_prefix,'serial_sequence'=>$seq,'ballot_serial'=>$serial,'status'=>'issued','polling_station_code'=>$station,'current_custodian_id'=>$custodianId,'issued_at'=>now(),'replacement_for_ballot_id'=>$spoiledId,'created_by'=>$actorId,'created_at'=>now(),'updated_at'=>now()]);
   $this->event($tenantId,$electionId,$new,'replacement_allocated',null,'issued',$station,$custodianId,$actorId,$reason,null,null,['replacement_for_ballot_id'=>$spoiledId]);
   $this->event($tenantId,$electionId,$spoiledId,'replacement_issued','spoiled','spoiled',$station,$custodianId,$actorId,$reason,$new);
   return ['spoiled_ballot_id'=>$spoiledId,'replacement_ballot_id'=>$new,'replacement_serial'=>$serial,'status'=>'issued'];
  },3);
 }
 private function election(int $tenantId,int $id,bool $lock=false): object {
  $q=DB::table('governance_elections')->where('tenant_id',$tenantId)->where('id',$id); if($lock)$q->lockForUpdate(); $r=$q->first();
  if(!$r) throw new NotFoundHttpException('Election was not found in this tenant.'); return $r;
 }
 private function ballot(int $tenantId,int $electionId,int $id,bool $lock=false): object {
  $q=DB::table('governance_election_manual_ballots')->where('tenant_id',$tenantId)->where('election_id',$electionId)->where('id',$id); if($lock)$q->lockForUpdate(); $r=$q->first();
  if(!$r) throw new NotFoundHttpException('Manual ballot was not found in this election and tenant.'); return $r;
 }
 private function assertCustodian(int $tenantId,int $custodianId): void {
  $member=DB::table('tenant_memberships')->where('tenant_id',$tenantId)->where('user_id',$custodianId)->exists();
  if(!$member) throw new ConflictHttpException('The assigned custodian is not a member of this tenant.');
 }
 private function assertAuthority(int $tenantId,int $electionId): void {
  $e=$this->election($tenantId,$electionId,true);
  if(!in_array($e->status,['authorized','scheduled','voting'],true)||empty($e->authority_evidence_id)||empty($e->authority_verified_by)||empty($e->authority_verified_at)) throw new ConflictHttpException('Physical ballot custody is blocked until election authority is independently verified and the election is authorized.');
  $ok=DB::table('governance_election_authority_evidence')->where('tenant_id',$tenantId)->where('election_id',$electionId)->where('id',$e->authority_evidence_id)->where('status','verified')->whereNotNull('reviewed_by')->whereNotNull('reviewed_at')->whereNotNull('verified_by')->whereNotNull('verified_at')->whereColumn('recorded_by','!=','reviewed_by')->whereColumn('recorded_by','!=','verified_by')->whereColumn('reviewed_by','!=','verified_by')->exists();
  if(!$ok) throw new ConflictHttpException('Physical ballot custody is blocked because authority evidence is not independently verified.');
 }
 private function event(int $tenantId,int $electionId,int $ballotId,string $type,?string $from,?string $to,?string $station,?int $toCustodian,int $actorId,?string $reason=null,?int $replacementId=null,?int $fromCustodian=null,?array $metadata=null): void {
  DB::table('governance_election_manual_ballot_custody_events')->insert(['tenant_id'=>$tenantId,'election_id'=>$electionId,'ballot_id'=>$ballotId,'event_type'=>$type,'from_status'=>$from,'to_status'=>$to,'polling_station_code'=>$station,'from_custodian_id'=>$fromCustodian,'to_custodian_id'=>$toCustodian,'actor_id'=>$actorId,'reason'=>$reason,'replacement_ballot_id'=>$replacementId,'metadata'=>$metadata?json_encode($metadata,JSON_THROW_ON_ERROR):null,'occurred_at'=>now(),'created_at'=>now()]);
 }
}