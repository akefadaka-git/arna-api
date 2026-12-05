<?php
declare(strict_types=1);
namespace MaaleArna\Arna\Core\Domains\Governance\Http\Controllers;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use MaaleArna\Arna\Core\Domains\Governance\Services\GovernanceElectionManualBallotService;
final class GovernanceElectionManualBallotController extends Controller {
 private function tenantId(): int { return (int)(function_exists('arna_tenant_id')?arna_tenant_id():0); }
 private function actor(Request $r): int { return (int)$r->user()->getAuthIdentifier(); }
 public function index(int $election,GovernanceElectionManualBallotService $s): JsonResponse { return response()->json(['success'=>true,'data'=>$s->list($this->tenantId(),$election)]); }
 public function allocate(int $election,Request $r,GovernanceElectionManualBallotService $s): JsonResponse {
  $d=$r->validate(['serial_prefix'=>['required','string','max:16','regex:/^[A-Za-z0-9][A-Za-z0-9-]*$/'],'quantity'=>['required','integer','min:1','max:5000']]);
  return response()->json(['success'=>true,'data'=>$s->allocate($this->tenantId(),$election,$d['serial_prefix'],(int)$d['quantity'],$this->actor($r))],201);
 }
 public function issue(int $election,int $ballot,Request $r,GovernanceElectionManualBallotService $s): JsonResponse {
  $d=$r->validate(['polling_station_code'=>['required','string','max:40'],'custodian_id'=>['required','integer','min:1','exists:users,id']]);
  return response()->json(['success'=>true,'data'=>$s->issue($this->tenantId(),$election,$ballot,$d['polling_station_code'],(int)$d['custodian_id'],$this->actor($r))]);
 }
 public function returnUnused(int $election,int $ballot,Request $r,GovernanceElectionManualBallotService $s): JsonResponse {
  $d=$r->validate(['reason'=>['required','string','min:3','max:2000']]);
  return response()->json(['success'=>true,'data'=>$s->returnUnused($this->tenantId(),$election,$ballot,$d['reason'],$this->actor($r))]);
 }
 public function spoil(int $election,int $ballot,Request $r,GovernanceElectionManualBallotService $s): JsonResponse {
  $d=$r->validate(['reason'=>['required','string','min:3','max:2000']]);
  return response()->json(['success'=>true,'data'=>$s->spoil($this->tenantId(),$election,$ballot,$d['reason'],$this->actor($r))]);
 }
 public function replace(int $election,int $ballot,Request $r,GovernanceElectionManualBallotService $s): JsonResponse {
  $d=$r->validate(['polling_station_code'=>['required','string','max:40'],'custodian_id'=>['required','integer','min:1','exists:users,id'],'reason'=>['required','string','min:3','max:2000']]);
  return response()->json(['success'=>true,'data'=>$s->replace($this->tenantId(),$election,$ballot,$d['polling_station_code'],(int)$d['custodian_id'],$this->actor($r),$d['reason'])],201);
 }
}