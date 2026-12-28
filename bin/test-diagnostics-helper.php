#!/usr/bin/env php
<?php
declare(strict_types=1);
require_once __DIR__ . '/../htdocs/api/diagnostics_helper.php';
function expect(bool $condition, string $message): void { if (!$condition) { fwrite(STDERR,"FAIL $message\n"); exit(1); } echo "PASS $message\n"; }
$redacted=diagnosticsRedact(['authorization'=>'Bearer secret','email'=>'person@example.test','nested'=>['token'=>'x','safe'=>3]]);
expect($redacted['authorization']==='[redacted]'&&$redacted['email']==='[redacted]'&&$redacted['nested']['token']==='[redacted]'&&$redacted['nested']['safe']===3,'recursive secret redaction');
expect(diagnosticsFingerprint(['component'=>'api','event_code'=>'x','category'=>'php','endpoint'=>'/items','source_file'=>'items.php','source_line'=>4])===diagnosticsFingerprint(['component'=>'api','event_code'=>'x','category'=>'php','endpoint'=>'/items','source_file'=>'items.php','source_line'=>4]),'stable incident fingerprint');
expect(diagnosticsSafeText('Bearer abc sk-secret person@example.test')==='[redacted] [redacted] [redacted]','message redaction');
expect(diagnosticsSeverity('critical')==='critical'&&diagnosticsSeverity('bad')==='error','severity normalization');
