<?php
declare(strict_types=1);
/** Deterministic PR validation planner; planning only, never dispatches tests. */
function fail(string $message): never { fwrite(STDERR, $message . PHP_EOL); exit(2); }
$base=$argv[1]??''; $head=$argv[2]??'';
foreach (['base'=>$base,'head'=>$head] as $label=>$sha) if (!preg_match('/^[a-f0-9]{40}$/i',$sha)) fail("Invalid {$label} SHA.");
$diff=[]; exec('git diff --name-only '.escapeshellarg($base).'...'.escapeshellarg($head),$diff,$status);
if($status!==0) fail('Unable to calculate changed files.');
$changed=array_values(array_unique(array_filter(array_map('trim',$diff)))); sort($changed,SORT_STRING);
$matches=static function(string $path,array $patterns):bool { foreach($patterns as $p){if(fnmatch($p,$path,FNM_PATHNAME)||fnmatch($p,$path))return true;if(str_ends_with($p,'/**')&&str_starts_with($path,substr($p,0,-2)))return true;}return false;};
$rules=[
'static-preflight'=>['label'=>'PHP syntax, Composer validation and dependency audit','patterns'=>['**/*.php','composer.json','composer.lock','phpunit.xml','phpunit.xml.dist','.php-cs-fixer.php','pint.json'],'order'=>10,'dedupe_group'=>'static'],
'tenant-authorization'=>['label'=>'Tenant, RBAC and effective-authorization regression','patterns'=>['arna_core/src/Authorization/**','arna_core/src/Tenancy/**','arna_core/src/Auth/**','app/Http/Middleware/**','app/Http/Controllers/Admin/TenantAccessController.php','database/seeders/*tenant*','database/seeders/*role*','database/seeders/*permission*','database/seeders/*membership*','database/migrations/*tenant*','database/migrations/*role*','database/migrations/*permission*','database/migrations/*membership*','database/migrations/*authorization*','tests/**/*Tenant*','tests/**/*Authorization*','tests/**/*Membership*','tests/**/*Permission*','tests/**/*Role*','tests/Feature/C09/**','routes/api.php','bootstrap/app.php','config/auth.php'],'order'=>20,'dedupe_group'=>'authorization'],
'shareholder-wallet-finance'=>['label'=>'Shareholder, wallet, dividend and finance integration','patterns'=>['arna_core/src/Domains/Shareholder/**','arna_core/src/Domains/Wallet/**','arna_core/src/Domains/Finance/**','tests/**/*Shareholder*','tests/**/*Wallet*','tests/**/*Dividend*','tests/**/*Finance*','tests/**/*ShareHolding*','database/migrations/*shareholder*','database/migrations/*dividend*','database/migrations/*wallet*','database/migrations/*finance*','database/seeders/*shareholder*','database/seeders/*dividend*','database/seeders/*wallet*','database/seeders/*finance*'],'order'=>30,'dedupe_group'=>'business-mysql'],
'governance-election'=>['label'=>'Governance, election and committee authorization','patterns'=>['arna_core/src/Domains/Governance/**','tests/**/*Governance*','tests/**/*Election*','tests/**/*Committee*','database/migrations/*governance*','database/migrations/*election*','database/migrations/*committee*','database/seeders/*governance*','database/seeders/*election*','database/seeders/*committee*'],'order'=>30,'dedupe_group'=>'business-mysql'],
'loan-domain'=>['label'=>'Loan lifecycle and tenant isolation','patterns'=>['arna_core/src/Domains/Loan/**','tests/**/*Loan*'],'order'=>30,'dedupe_group'=>'business-mysql'],
'documents-domain'=>['label'=>'Document issuance and workflow integrity','patterns'=>['arna_core/src/Domains/Documents/**','tests/**/*Document*','tests/**/*Certificate*'],'order'=>30,'dedupe_group'=>'business-mysql'],
'mysql-integration-config'=>['label'=>'Consolidated MySQL integration configuration','patterns'=>['.phpunit.mysql.consolidation.xml'],'order'=>30,'dedupe_group'=>'business-mysql'],
'http-contracts'=>['label'=>'Changed HTTP routes, controllers and API contract tests','patterns'=>['routes/**','app/Http/Controllers/**','tests/**/*Http*','tests/**/*Route*','tests/**/*Api*'],'order'=>25,'dedupe_group'=>'http-contracts'],
'clean-install-migrations'=>['label'=>'One clean-install migration/seed acceptance gate','patterns'=>['database/migrations/**','database/seeders/**','arna_core/src/**/Database/Migrations/**','composer.json','composer.lock'],'order'=>40,'dedupe_group'=>'migration-install'],
'full-suite'=>['label'=>'Full PHPUnit suite for global runtime/test-harness changes','patterns'=>['composer.json','composer.lock','phpunit.xml','phpunit.xml.dist','bootstrap/**','app/Providers/**','tests/TestCase.php','tests/CreatesApplication.php','tests/Support/**'],'order'=>50,'dedupe_group'=>'full-suite'],
];
$selected=[];$reasons=[];
foreach($changed as $path)foreach($rules as $gate=>$rule)if($matches($path,$rule['patterns'])){$selected[$gate]=$rule;$reasons[$gate][]=$path;}
if(isset($selected['full-suite']))unset($selected['http-contracts'],$reasons['http-contracts']);
$business=array_values(array_intersect(['shareholder-wallet-finance','governance-election','loan-domain','documents-domain','mysql-integration-config'],array_keys($selected)));
if(count($business)>1||(count($business)===1&&$business[0]==='mysql-integration-config')){$files=[];foreach($business as $g)$files=array_merge($files,$reasons[$g]??[]);$selected['business-mysql-integration']=['label'=>'One MySQL integration slot for affected domains: '.implode(', ',$business),'order'=>30,'dedupe_group'=>'business-mysql'];$reasons['business-mysql-integration']=array_values(array_unique($files));foreach($business as $g)unset($selected[$g],$reasons[$g]);}
$plan=[];foreach($selected as $gate=>$rule)$plan[]=['gate'=>$gate,'label'=>$rule['label'],'order'=>$rule['order'],'dedupe_group'=>$rule['dedupe_group'],'changed_files'=>array_values(array_unique($reasons[$gate]??[]))];
usort($plan,static fn(array $a,array $b):int=>[$a['order'],$a['gate']]<=>[$b['order'],$b['gate']]);
$result=['schema_version'=>1,'mode'=>'plan-only','base_sha'=>$base,'head_sha'=>$head,'changed_file_count'=>count($changed),'changed_files'=>$changed,'selected_gate_count'=>count($plan),'gates'=>$plan,'execution_policy'=>['max_parallel_gates'=>1,'reuse_passing_evidence'=>true,'evidence_key'=>'gate_id + head_sha + workflow_definition_sha + relevant_input_fingerprint','dispatch_enabled'=>false,'tests_executed'=>false]];
$json=json_encode($result,JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES);if($json===false)fail('Unable to serialize plan.');echo $json.PHP_EOL;
$out=getenv('GITHUB_OUTPUT');if($out!==false&&$out!=='')file_put_contents($out,'plan_json<<PLAN'.PHP_EOL.$json.PHP_EOL.'PLAN'.PHP_EOL,FILE_APPEND);
