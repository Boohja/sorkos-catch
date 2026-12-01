<?php

declare(strict_types=1);
$root = dirname(__DIR__);
require $root . '/app/bootstrap.php';
$failures = 0;
$test = function (string $name, callable $case) use (&$failures): void {
    try {
        $case();
        echo "PASS $name\n";
    } catch (Throwable $e) {
        $failures++;
        echo "FAIL $name: {$e->getMessage()}\n";
    }
};
$test('UUID format', function () {
    if (!preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/', Catch\Core\Id::uuid())) {
        throw new RuntimeException('Invalid UUID');
    }
});
$test('Capture validation requires content', function () {
    $errors = (new Catch\Validation\CaptureValidator())->validate(['client_capture_id' => 'test','type' => 'text']);
    if (!isset($errors['content'])) {
        throw new RuntimeException('Content accepted');
    }
});
$test('Capture validation accepts text', function () {
    $errors = (new Catch\Validation\CaptureValidator())->validate(['client_capture_id' => 'test','type' => 'text','text' => 'Hello']);
    if ($errors) {
        throw new RuntimeException(json_encode($errors));
    }
});
$test('Generated capture titles stay readable without losing Unicode', function () {
    $short = Catch\Support\CaptureTitle::shorten('A short title');
    $long = Catch\Support\CaptureTitle::shorten(str_repeat('movement 🧘‍♂️ ', 20));
    if ($short !== 'A short title' || $long === null || mb_strlen($long) > 100 || !str_ends_with($long, '...')) {
        throw new RuntimeException('Generated titles are not capped at 100 characters');
    }
});
$test('Voice capture display titles use transcripts without changing stored content', function () use ($root) {
    $view = new Catch\Core\View($root . '/app/Views');
    $prepare = (new ReflectionClass($view))->getMethod('prepareCapture');
    $capture = ['id' => 'voice-test', 'type' => 'audio', 'extracted_text' => "  Call Alice\n tomorrow  "];
    $prepared = $prepare->invoke($view, $capture);
    if ($prepared['view']['title'] !== 'Call Alice tomorrow' || $prepared['title'] !== null || $prepared['extracted_text'] !== $capture['extracted_text']) {
        throw new RuntimeException('The transcript display title changed stored content or retained line breaks');
    }
    foreach ([
        ['title' => 'My recording', 'expected' => 'My recording'],
        ['text' => 'Recording context', 'expected' => 'Recording context'],
        ['extracted_text' => " \n ", 'expected' => 'Attachment'],
        ['type' => 'image', 'expected' => 'Attachment'],
        ['type' => 'mixed', 'attachments' => [['mime_type' => 'audio/mp4']], 'expected' => 'Call Alice tomorrow'],
    ] as $case) {
        $result = $prepare->invoke($view, array_replace($capture, $case));
        if ($result['view']['title'] !== $case['expected']) {
            throw new RuntimeException('Voice display title precedence or attachment detection failed');
        }
    }
    $long = $prepare->invoke($view, array_replace($capture, ['extracted_text' => str_repeat('Übermorgen anrufen. ', 30)]));
    if (mb_strlen($long['view']['title']) > 100 || !str_contains($long['view']['title'], 'Übermorgen') || !preg_match('/(?:\.\.\.|…)$/u', $long['view']['title'])) {
        throw new RuntimeException('Long transcript display titles were not shortened safely');
    }
});
$test('Unknown captures resolve content and reject unsupported attachments', function () use ($root) {
    $config = Catch\Core\Config::load($root);
    $uploads = new Catch\Services\UploadService($config, sys_get_temp_dir());
    $service = new Catch\Services\CaptureService(new Catch\Core\Database($config), new Catch\Validation\CaptureValidator(), $uploads);
    $normalize = (new ReflectionClass($service))->getMethod('normalizeUnknownInput');
    $url = $normalize->invoke($service, ['type' => 'unknown','text' => 'https://example.com/article','extracted_text' => 'https://example.com/article'], []);
    if ($url['type'] !== 'url' || $url['url'] !== 'https://example.com/article' || $url['text'] !== null) {
        throw new RuntimeException('A lone URL was not promoted');
    }
    $text = $normalize->invoke($service, ['type' => 'unknown','text' => 'First line' . PHP_EOL . 'Second line','extracted_text' => 'First line Second line'], []);
    if ($text['type'] !== 'text' || $text['title'] !== 'First line' || $text['extracted_text'] !== 'First line Second line') {
        throw new RuntimeException('Text was not classified without destroying OCR output');
    }
    $ocr = $normalize->invoke($service, ['type' => 'unknown','extracted_text' => 'Recognized date: tomorrow'], []);
    if ($ocr['type'] !== 'text' || $ocr['text'] !== 'Recognized date: tomorrow') {
        throw new RuntimeException('OCR-only input was not preserved as text');
    }
    $png = tempnam(sys_get_temp_dir(), 'catch-unknown-png-');
    $pdf = tempnam(sys_get_temp_dir(), 'catch-unknown-pdf-');
    $wav = tempnam(sys_get_temp_dir(), 'catch-unknown-wav-');
    $plain = tempnam(sys_get_temp_dir(), 'catch-unknown-txt-');
    try {
        file_put_contents($png, base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII='));
        file_put_contents($pdf, "%PDF-1.4\n1 0 obj<</Type/Catalog>>endobj\n%%EOF");
        file_put_contents($wav, base64_decode('UklGRiQAAABXQVZFZm10IBAAAAABAAEAQB8AAEAfAAABAAgAZGF0YQAAAAA='));
        file_put_contents($plain, 'not an image');
        $imageFile = ['attachment' => ['name' => 'pixel.png','tmp_name' => $png,'error' => UPLOAD_ERR_OK,'size' => filesize($png)]];
        $image = $normalize->invoke($service, ['type' => 'unknown','extracted_text' => 'pixel'], $imageFile);
        if ($image['type'] !== 'image' || $image['title'] !== 'pixel.png') {
            throw new RuntimeException('Image input was not classified');
        }
        $mixed = $normalize->invoke($service, ['type' => 'unknown','text' => 'Context'], $imageFile);
        if ($mixed['type'] !== 'mixed') {
            throw new RuntimeException('Text plus image was not classified as mixed');
        }
        $pdfFile = ['attachment' => ['name' => 'paper.pdf','tmp_name' => $pdf,'error' => UPLOAD_ERR_OK,'size' => filesize($pdf)]];
        $document = $normalize->invoke($service, ['type' => 'unknown','extracted_text' => 'Thesis OCR'], $pdfFile);
        if ($document['type'] !== 'file' || $document['title'] !== 'paper.pdf') {
            throw new RuntimeException('PDF input was not classified');
        }
        $audioFile = ['attachment' => ['name' => 'memo.wav','tmp_name' => $wav,'error' => UPLOAD_ERR_OK,'size' => filesize($wav)]];
        $audio = $normalize->invoke($service, ['type' => 'unknown','extracted_text' => 'Call Alice tomorrow'], $audioFile);
        if ($audio['type'] !== 'audio' || $audio['title'] !== 'memo.wav' || $audio['extracted_text'] !== 'Call Alice tomorrow' || isset($audio['text'])) {
            throw new RuntimeException('Audio input was not classified without preserving the recording as the source');
        }
        $plainFile = ['attachment' => ['name' => 'notes.txt','tmp_name' => $plain,'error' => UPLOAD_ERR_OK,'size' => filesize($plain)]];
        $plainDocument = $normalize->invoke($service, ['type' => 'unknown'], $plainFile);
        if ($plainDocument['type'] !== 'file' || $plainDocument['title'] !== 'notes.txt') {
            throw new RuntimeException('Plain-text file input was not classified');
        }
        $tinyRoot = sys_get_temp_dir() . '/catch-unknown-config-' . bin2hex(random_bytes(4));
        mkdir($tinyRoot . '/config', 0777, true);
        file_put_contents($tinyRoot . '/config/config.ini', "[uploads]\nmax_bytes=10\nallowed_mime=\"image/png,application/pdf\"\n");
        try {
            $tinyUploads = new Catch\Services\UploadService(Catch\Core\Config::load($tinyRoot), sys_get_temp_dir());
            $allowedProperty = (new ReflectionClass($tinyUploads))->getProperty('allowed');
            if (!in_array('audio/x-m4a', $allowedProperty->getValue($tinyUploads), true)) {
                throw new RuntimeException('Apple M4A audio was removed by a configured MIME override');
            }
            try {
                $tinyUploads->inspectUnknownAttachment($imageFile['attachment']);
                throw new RuntimeException('Oversized attachment was accepted');
            } catch (RuntimeException $error) {
                if (!str_contains($error->getMessage(), 'upload limit')) {
                    throw $error;
                }
            }
        } finally {
            @unlink($tinyRoot . '/config/config.ini');
            @rmdir($tinyRoot . '/config');
            @rmdir($tinyRoot);
        }
    } finally {
        @unlink($png);
        @unlink($pdf);
        @unlink($wav);
        @unlink($plain);
    }
    $spec = json_decode((string)file_get_contents($root . '/public/docs/api/openapi.json'), true, 512, JSON_THROW_ON_ERROR);
    if (!in_array('unknown', $spec['components']['schemas']['CaptureType']['enum'] ?? [], true) || in_array('unknown', $spec['components']['schemas']['StoredCaptureType']['enum'] ?? [], true)) {
        throw new RuntimeException('OpenAPI does not distinguish unknown input from stored types');
    }
});
$test('Prerelease access permits only the configured Sorkos user', function () use ($root) {
    $directory = sys_get_temp_dir() . '/catch-access-' . bin2hex(random_bytes(6));
    mkdir($directory . '/config', 0777, true);
    file_put_contents($directory . '/config/config.ini', "[access]\nprerelease=true\nallowed_sorkos_user_id=usr_allowed\n");
    $policy = new Catch\Core\AccessPolicy(Catch\Core\Config::load($directory));
    if (!$policy->allowsSorkosUserId('usr_allowed') || $policy->allowsSorkosUserId('usr_other') || $policy->allowsSorkosUserId('')) {
        throw new RuntimeException('Prerelease allowlist failed');
    }unlink($directory . '/config/config.ini');
    rmdir($directory . '/config');
    rmdir($directory);
});
$test('Released access does not require an allowlist', function () use ($root) {
    $directory = sys_get_temp_dir() . '/catch-access-' . bin2hex(random_bytes(6));
    mkdir($directory . '/config', 0777, true);
    file_put_contents($directory . '/config/config.ini', "[access]\nprerelease=false\n");
    $policy = new Catch\Core\AccessPolicy(Catch\Core\Config::load($directory));
    if (!$policy->allowsSorkosUserId('usr_any')) {
        throw new RuntimeException('Released access was denied');
    }unlink($directory . '/config/config.ini');
    rmdir($directory . '/config');
    rmdir($directory);
});
$test('Auth exchange is compatible with PHP 8.5', function () use ($root) {
    $source = (string)file_get_contents($root . '/app/Services/AuthService.php');
    if (str_contains($source, 'curl_' . 'close(')) {
        throw new RuntimeException('Deprecated cURL close call found');
    }
});
$test('Shortcut responses expose exactly one flat string', function () {
    $success = Catch\Http\Response::shortcutPayload('', 'capture-id');
    $failure = Catch\Http\Response::shortcutPayload('Failed.', '');
    if ($success !== ['result' => 'capture-id'] || $failure !== ['error' => 'Failed.']) {
        throw new RuntimeException('Invalid shortcut response envelope');
    }foreach ([['',''],['Failed.','capture-id']] as [$error,$result]) {
        try {
            Catch\Http\Response::shortcutPayload($error, $result);
            throw new RuntimeException('Ambiguous shortcut response accepted');
        } catch (LogicException) {
        }
    }
});
$test('Capture ID fallback preserves client precedence and rejects device tokens', function () {
    $class = new ReflectionClass(Catch\Controllers\Api\CaptureController::class);
    $controller = $class->newInstanceWithoutConstructor();
    $method = $class->getMethod('clientCaptureId');
    if ($method->invoke($controller, 'manual-id', 'header-id') !== 'manual-id') {
        throw new RuntimeException('Body capture ID did not take precedence');
    }if ($method->invoke($controller, null, 'header-id') !== 'header-id') {
        throw new RuntimeException('Idempotency key was not used');
    }foreach ([[null,null],['',''],['catch_device_secret',null],[null,'catch_device_secret']] as $values) {
        $generated = $method->invoke($controller, ...$values);
        if (!preg_match('/^client_capture_[0-9a-f]{32}$/', $generated)) {
            throw new RuntimeException('Safe random capture ID was not generated');
        }
    }
});
$test('Pairing codes are ten numeric digits', function () {
    $class = new ReflectionClass(Catch\Repositories\DeviceRepository::class);
    $repository = $class->newInstanceWithoutConstructor();
    $generate = $class->getMethod('newCode');
    $normalize = $class->getMethod('normalizeCode');
    for ($i = 0;$i < 100;$i++) {
        [$plain,$display] = $generate->invoke($repository);
        if (!preg_match('/^[1-9]\d{9}$/', $plain) || !preg_match('/^[1-9]\d{4} \d{5}$/', $display) || $normalize->invoke($repository, $display) !== $plain) {
            throw new RuntimeException('Invalid numeric pairing code');
        }
    }foreach (['1234567890','12345 67890','12345-67890'] as $valid) {
        if ($normalize->invoke($repository, $valid) !== '1234567890') {
            throw new RuntimeException('Valid pairing code rejected');
        }
    }foreach (['0123456789','123456789','12345678901','12345A6789'] as $invalid) {
        if ($normalize->invoke($repository, $invalid) !== null) {
            throw new RuntimeException('Invalid pairing code accepted');
        }
    }if (Catch\Repositories\DeviceRepository::PAIRING_CODE_TTL_MINUTES !== 15) {
        throw new RuntimeException('Unexpected pairing code lifetime');
    }
});
$test('Extension pairing keeps tokens out of approval URLs', function () use ($root) {
    $migration = (string)file_get_contents($root . '/database/migrations/003_extension_pairing.sql');
    foreach (['code_challenge CHAR(43)','token_encrypted TEXT','expires_at DATETIME(6)'] as $required) {
        if (!str_contains($migration, $required)) {
            throw new RuntimeException('Extension pairing migration is missing ' . $required);
        }
    }
    $controller = (string)file_get_contents($root . '/app/Controllers/Api/ExtensionController.php');
    if (
        !str_contains($controller, "http_build_query(['request' => \$pairing['request_id']]")
        || str_contains($controller, "http_build_query(['device_token' =>")
    ) {
        throw new RuntimeException('Approval URL does not contain only the short-lived request ID');
    }
    $background = (string)file_get_contents($root . '/extension/src/background.js');
    $browser = (string)file_get_contents($root . '/extension/src/shared/browser.js');
    if (!str_contains($background, "crypto.subtle.digest('SHA-256'") || !str_contains($browser, 'storage.local')) {
        throw new RuntimeException('Extension verifier or extension storage is missing');
    }
});
$test('CLI authorization issues hash-only read tokens', function () use ($root) {
    $migration = (string) file_get_contents($root . '/database/migrations/012_cli_tokens.sql');
    foreach (["'cli'", 'expires_at DATETIME(6)', 'revoked_at DATETIME(6)', 'code_challenge CHAR(43)'] as $required) {
        if (!str_contains($migration, $required)) {
            throw new RuntimeException('CLI token migration is missing ' . $required);
        }
    }
    if (str_contains($migration, 'token_encrypted')) {
        throw new RuntimeException('CLI bearer tokens must not be stored reversibly');
    }
    $repository = (string) file_get_contents($root . '/app/Repositories/CliAuthRepository.php');
    foreach (["'catch_cli_'", "hash('sha256', \$token)", 'capture:read'] as $required) {
        if (!str_contains($repository, $required)) {
            throw new RuntimeException('CLI authorization repository is missing ' . $required);
        }
    }
    if (str_contains($repository, 'SecretBox') || str_contains($repository, 'token_encrypted')) {
        throw new RuntimeException('CLI bearer token is stored reversibly');
    }
    $controller = (string) file_get_contents($root . '/app/Controllers/Api/CliController.php');
    if (!str_contains($controller, "http_build_query(['login' => \$request['login_id']]") || str_contains($controller, "http_build_query(['token' =>")) {
        throw new RuntimeException('CLI approval URL may expose more than the temporary login ID');
    }
});
$test('OpenAPI documents every public machine route', function () use ($root) {
    $source = (string)file_get_contents($root . '/app/Core/Application.php');
    preg_match_all("/\\\$f3->route\\('([A-Z]+) ([^']+)'/", $source, $matches, PREG_SET_ORDER);
    $routes = [];
    foreach ($matches as $match) {
        if ($match[2] !== '/health' && !str_starts_with($match[2], '/api/')) {
            continue;
        }$path = preg_replace('/@([A-Za-z_][A-Za-z0-9_]*)/', '{$1}', $match[2]);
        $routes[] = $match[1] . ' ' . $path;
    }$spec = json_decode((string)file_get_contents($root . '/public/docs/api/openapi.json'), true, 512, JSON_THROW_ON_ERROR);
    $documented = [];
    foreach ($spec['paths'] as $path => $methods) {
        foreach ($methods as $method => $operation) {
            if (in_array($method, ['get','post','put','patch','delete'], true)) {
                $documented[] = strtoupper($method) . ' ' . $path;
            }
        }
    }sort($routes);
    sort($documented);
    if ($routes !== $documented) {
        throw new RuntimeException('OpenAPI route inventory differs from Application routes: ' . json_encode(['routes' => $routes,'documented' => $documented]));
    }
});
$test('Capture aliases document their respective multipart attachment shapes', function () use ($root) {
    $spec = json_decode((string)file_get_contents($root . '/public/docs/api/openapi.json'), true, 512, JSON_THROW_ON_ERROR);
    $shortcut = $spec['paths']['/api/shortcut/captures']['post']['requestBody']['$ref'] ?? null;
    $versioned = $spec['paths']['/api/v1/captures']['post']['requestBody']['$ref'] ?? null;
    if ($shortcut !== '#/components/requestBodies/ShortcutCaptureRequest' || $versioned !== '#/components/requestBodies/CaptureRequest') {
        throw new RuntimeException('Capture aliases use the wrong request bodies');
    }$shortcutContent = $spec['components']['requestBodies']['ShortcutCaptureRequest']['content'] ?? [];
    $versionedContent = $spec['components']['requestBodies']['CaptureRequest']['content'] ?? [];
    if (array_key_first($shortcutContent) !== 'multipart/form-data' || array_key_first($versionedContent) !== 'multipart/form-data') {
        throw new RuntimeException('Multipart form data is not the default documented capture format');
    }$shortcutProperties = $shortcutContent['multipart/form-data']['schema']['allOf'][1]['properties'] ?? [];
    $versionedProperties = $versionedContent['multipart/form-data']['schema']['allOf'][1]['properties'] ?? [];
    if (($shortcutProperties['attachment']['format'] ?? null) !== 'binary' || isset($shortcutProperties['attachments[]']) || !isset($versionedProperties['attachments[]'])) {
        throw new RuntimeException('Shortcut and versioned attachment fields are not distinct');
    }$controllerClass = new ReflectionClass(Catch\Controllers\Api\CaptureController::class);
    $controller = $controllerClass->newInstanceWithoutConstructor();
    $count = $controllerClass->getMethod('uploadedFileCount');
    $two = ['attachments' => ['error' => [UPLOAD_ERR_OK,UPLOAD_ERR_OK]]];
    if ($count->invoke($controller, $two) !== 2) {
        throw new RuntimeException('Shortcut multi-file enforcement cannot count uploads');
    }$tagNames = $controllerClass->getMethod('tagNames');
    if ($tagNames->invoke($controller, ' Work,follow up,WORK,, ') !== ['work','follow up']) {
        throw new RuntimeException('Capture tags are not normalized and deduplicated');
    }$tags = $spec['components']['schemas']['CaptureInput']['properties']['tags'] ?? null;
    if (($tags['type'] ?? null) !== 'string' || !str_contains((string) ($tags['description'] ?? ''), 'comma-separated')) {
        throw new RuntimeException('Capture tags are not documented as a comma-separated string');
    }$typeDescription = $spec['components']['schemas']['CaptureType']['description'] ?? '';
    $textDescription = $spec['components']['schemas']['CaptureInput']['properties']['text']['description'] ?? '';
    $extractedDescription = $spec['components']['schemas']['CaptureInput']['properties']['extracted_text']['description'] ?? '';
    if (!str_contains($typeDescription, 'voice-to-text') || !str_contains($textDescription, 'voice-to-text') || !str_contains($extractedDescription, 'does not satisfy')) {
        throw new RuntimeException('Voice-to-text field semantics are not documented');
    }
});
$test('OpenAPI documents verifier-protected extension pairing', function () use ($root) {
    $spec = json_decode((string)file_get_contents($root . '/public/docs/api/openapi.json'), true, 512, JSON_THROW_ON_ERROR);
    foreach (['/api/extension/pairing-requests','/api/extension/pairing-requests/{request}/exchange','/api/extension/disconnect'] as $path) {
        if (!isset($spec['paths'][$path]['post'])) {
            throw new RuntimeException('Missing extension endpoint ' . $path);
        }
    }$challenge = $spec['components']['schemas']['ExtensionPairingStartRequest']['properties']['code_challenge'] ?? [];
    if (($challenge['minLength'] ?? 0) !== 43 || ($challenge['maxLength'] ?? 0) !== 43) {
        throw new RuntimeException('Code challenge constraints are missing');
    }
});
$test('Extension pairing failures are logged and service-safe', function () use ($root) {
    $controller = (string)file_get_contents($root . '/app/Controllers/Api/ExtensionController.php');
    foreach (['pairing_unavailable','storage/logs/extension.log','503'] as $required) {
        if (!str_contains($controller, $required)) {
            throw new RuntimeException('Extension pairing failure handling is missing ' . $required);
        }
    }
});
$test('Capture provenance keeps clients linked without deleting history', function () use ($root) {
    $migration = (string)file_get_contents($root . '/database/migrations/004_capture_provenance.sql');
    foreach (['client_type ENUM','user_agent VARCHAR(500)','device_id CHAR(36)','ON DELETE SET NULL'] as $required) {
        if (!str_contains($migration, $required)) {
            throw new RuntimeException('Capture provenance migration is missing ' . $required);
        }
    }$clientMigration = (string)file_get_contents($root . '/database/migrations/020_client_device_model.sql');
    foreach (['catch_devices TO catch_clients','CHANGE COLUMN device_id client_id','CREATE TABLE catch_devices'] as $required) {
        if (!str_contains($clientMigration, $required)) {
            throw new RuntimeException('Client/device split migration is missing ' . $required);
        }
    }$repository = (string)file_get_contents($root . '/app/Repositories/DeviceRepository.php');
    foreach (['DELETE FROM catch_client_tokens','UPDATE catch_clients SET status=','ensureWebClient'] as $required) {
        if (!str_contains($repository, $required)) {
            throw new RuntimeException('Device revocation or web registration is missing ' . $required);
        }
    }
});
$test('Every pairing approval assigns a client to a physical device', function () use ($root) {
    $extension = (string) file_get_contents($root . '/app/Controllers/Web/PairController.php');
    $cli = (string) file_get_contents($root . '/app/Controllers/Web/CliAuthController.php');
    $setup = (string) file_get_contents($root . '/app/Controllers/Web/DeviceController.php');
    $views = (string) file_get_contents($root . '/app/Views/pair/index.html')
        . (string) file_get_contents($root . '/app/Views/cli/authorize.html')
        . (string) file_get_contents($root . '/app/Views/devices/_physical_device_fields.html');
    foreach (['resolveDevice', 'createPhysicalDevice', 'device_id'] as $required) {
        if (!str_contains($extension . $cli, $required)) {
            throw new RuntimeException('Browser or CLI pairing device assignment is missing ' . $required);
        }
    }
    foreach (['resolvePhysicalDevice', 'physicalDeviceId'] as $required) {
        if (!str_contains($setup, $required)) {
            throw new RuntimeException('Shortcut or API pairing device assignment is missing ' . $required);
        }
    }
    foreach (['New device', 'new_device_name', 'new_device_type'] as $required) {
        if (!str_contains($views, $required)) {
            throw new RuntimeException('Pairing device choice is missing ' . $required);
        }
    }
});
$test('Extension validates revoked connections and supports images', function () use ($root) {
    $application = (string)file_get_contents($root . '/app/Core/Application.php');
    $background = (string)file_get_contents($root . '/extension/src/background.js');
    $storage = (string)file_get_contents($root . '/extension/src/shared/storage.js');
    $manifest = json_decode((string)file_get_contents($root . '/extension/manifest.firefox.json'), true, 512, JSON_THROW_ON_ERROR);
    if (!str_contains($application, 'GET /api/extension/connection')) {
        throw new RuntimeException('Connection validation endpoint is missing');
    }foreach (['catch-image','feedback.toast','remoteAttachmentUrl','source_url','source_title','capture_method','extension_version','history.get'] as $required) {
        if (!str_contains($background, $required)) {
            throw new RuntimeException('Extension capture feedback, image handling, provenance, or history is missing ' . $required);
        }
    }foreach (['recordCaptureEvent','getCaptureHistory','slice(0, 20)'] as $required) {
        if (!str_contains($storage, $required)) {
            throw new RuntimeException('Extension history storage is missing ' . $required);
        }
    }if (($manifest['action']['default_area'] ?? null) !== 'navbar') {
        throw new RuntimeException('Firefox action does not default to the toolbar');
    }
});
$test('Remote Reddit previews resolve to their canonical original', function () {
    $service = new Catch\Services\RemoteContentService();
    $method = (new ReflectionClass($service))->getMethod('canonicalImageUrl');
    $preview = 'https://preview.redd.it/example-v0-ols9a6zsjoqg1.png?width=307';
    if ($method->invoke($service, $preview) !== 'https://i.redd.it/ols9a6zsjoqg1.png') {
        throw new RuntimeException('Reddit preview URL was not normalized');
    }

    $payload = (new ReflectionClass($service))->getMethod('imagePayload');
    $extensionless = $payload->invoke($service, [
        'body' => 'image-bytes',
        'type' => 'image/webp',
        'url' => 'https://images.example.test/rendered-image',
    ]);
    if ($extensionless['name'] !== 'rendered-image.webp') {
        throw new RuntimeException('Extensionless image responses do not receive a MIME-derived filename');
    }
});
$test('Browser labels distinguish common desktop clients', function () {
    $firefox = Catch\Services\BrowserInfo::fromUserAgent('Mozilla/5.0 (Windows NT 10.0; Win64; x64; rv:149.0) Gecko/20100101 Firefox/149.0');
    $edge = Catch\Services\BrowserInfo::fromUserAgent('Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 Chrome/150.0 Safari/537.36 Edg/150.0');
    if ($firefox['label'] !== 'Firefox on Windows' || $edge['label'] !== 'Microsoft Edge on Windows') {
        throw new RuntimeException('Browser labels are not specific enough');
    }
    if ($firefox['osKey'] !== 'windows' || $firefox['clientIcon'] !== 'brand-firefox') {
        throw new RuntimeException('Browser identity metadata is incomplete');
    }
});
$test('Catch numbers are durable per-user references', function () use ($root) {
    $migration = (string)file_get_contents($root . '/database/migrations/002_capture_numbers.sql');
    foreach (['next_catch_number','ROW_NUMBER() OVER (PARTITION BY user_id ORDER BY created_at, id)','UNIQUE KEY uq_captures_user_number (user_id, catch_number)'] as $required) {
        if (!str_contains($migration, $required)) {
            throw new RuntimeException('Capture number migration is incomplete: ' . $required);
        }
    }$repository = (string)file_get_contents($root . '/app/Repositories/CaptureRepository.php');
    if (!str_contains($repository, 'FOR UPDATE') || !str_contains($repository, 'next_catch_number = next_catch_number + 1')) {
        throw new RuntimeException('Catch number allocation is not transaction-safe');
    }$controller = (string)file_get_contents($root . '/app/Controllers/Api/CaptureController.php');
    if (!str_contains($controller, "Response::shortcut('', (string) \$capture['catch_number']") || !str_contains($controller, "'catch_number' => (int) \$capture['catch_number']")) {
        throw new RuntimeException('Capture APIs do not return catch numbers');
    }$spec = json_decode((string)file_get_contents($root . '/public/docs/api/openapi.json'), true, 512, JSON_THROW_ON_ERROR);
    if (($spec['components']['schemas']['CatchNumber']['readOnly'] ?? false) !== true || !in_array('catch_number', $spec['components']['schemas']['CreateCaptureResponse']['required'] ?? [], true)) {
        throw new RuntimeException('OpenAPI does not expose catch numbers');
    }
});
$test('Inbox bulk delete is confirmed and permanently removes related data', function () use ($root) {
    $application = (string)file_get_contents($root . '/app/Core/Application.php');
    $controller = (string)file_get_contents($root . '/app/Controllers/Web/CaptureController.php');
    $repository = (string)file_get_contents($root . '/app/Repositories/CaptureRepository.php');
    $view = (string)file_get_contents($root . '/app/Views/captures/index.html');
    $list = (string)file_get_contents($root . '/app/Views/captures/_list.html');
    $item = (string)file_get_contents($root . '/app/Views/captures/_item.html');
    $script = (string)file_get_contents($root . '/public/assets/js/capture-bulk.js');
    $style = (string)file_get_contents($root . '/public/assets/css/capture-bulk.css');
    foreach (['POST /captures/bulk-delete','bulkDelete'] as $required) {
        if (!str_contains($application, $required)) {
            throw new RuntimeException('Bulk delete route is missing ' . $required);
        }
    }foreach (['attachmentFilesDeletable','removeAttachmentFiles','unlink(','flash_success'] as $required) {
        if (!str_contains($controller, $required)) {
            throw new RuntimeException('Bulk deletion does not safely remove attachment files or report success: ' . $required);
        }
    }foreach (['DELETE FROM catch_captures','FOR UPDATE','beginTransaction','rollBack'] as $required) {
        if (!str_contains($repository, $required)) {
            throw new RuntimeException('Bulk database deletion is not permanent or transactional: ' . $required);
        }
    }foreach (['data-bulk-delete-dialog','This action cannot be undone','data-bulk-actions'] as $required) {
        if (!str_contains($view, $required)) {
            throw new RuntimeException('Bulk confirmation UI is missing ' . $required);
        }
    }foreach (['name="capture_ids[]"','form="{{ @bulkFormId }}"'] as $required) {
        if (!str_contains($list . $item, $required)) {
            throw new RuntimeException('Capture selections are not associated with the bulk form');
        }
    }foreach (['showModal','form.hidden = total === 0','requestSubmit'] as $required) {
        if (!str_contains($script, $required)) {
            throw new RuntimeException('Bulk visibility or confirmation behavior is missing ' . $required);
        }
    }$compactStyle = preg_replace('/\s+/', '', $style);
    if (!str_contains($compactStyle, 'position:fixed') || !str_contains($compactStyle, 'justify-content:flex-end')) {
        throw new RuntimeException('Bulk action bar is not fixed and right aligned');
    }
});
$test('Lists are absent from the active application', function () use ($root) {
    foreach ([
        '/app/Repositories/ListRepository.php',
        '/app/Controllers/Web/ListController.php',
        '/app/Views/captures/_list_dialog.html',
        '/public/assets/js/capture-lists.js',
        '/public/assets/css/lists.css',
    ] as $removed) {
        if (is_file($root . $removed)) {
            throw new RuntimeException('Removed list feature file remains: ' . $removed);
        }
    }
    $active = (string)file_get_contents($root . '/app/Core/Application.php')
        . (string)file_get_contents($root . '/app/Repositories/CaptureRepository.php')
        . (string)file_get_contents($root . '/app/Views/layout.html')
        . (string)file_get_contents($root . '/app/Views/captures/show.html')
        . (string)file_get_contents($root . '/app/Views/captures/index.html');
    foreach (['/lists', 'ListRepository', 'ListController', 'catch_capture_lists', 'data-open-list-dialog'] as $removed) {
        if (str_contains($active, $removed)) {
            throw new RuntimeException('Active list feature reference remains: ' . $removed);
        }
    }
});
$test('Audio attachments retain transcripts and report rejected MIME details', function () use ($root) {
    $service = (string)file_get_contents($root . '/app/Services/CaptureService.php');
    $upload = (string)file_get_contents($root . '/app/Services/UploadService.php');
    $detail = (string)file_get_contents($root . '/app/Views/captures/show.html');
    foreach (['hasAudio','extracted_text','UnsupportedAttachmentException'] as $required) {
        if (!str_contains($service, $required)) {
            throw new RuntimeException('Audio capture behavior is incomplete: ' . $required);
        }
    }foreach (['audio/x-m4a','audio/x-caf','Detected MIME type','file extension'] as $required) {
        if (!str_contains($upload, $required)) {
            throw new RuntimeException('Audio MIME support or diagnostics are incomplete: ' . $required);
        }
    }
    if (!str_contains($detail, '<audio controls') || !str_contains($detail, "'Transcript'")) {
        throw new RuntimeException('Audio detail playback or transcript rendering is missing');
    }
});
$test('Capture detail keeps extracted text compact and manages tags in a modal', function () use ($root) {
    $detail = (string)file_get_contents($root . '/app/Views/captures/show.html');
    $dialog = (string)file_get_contents($root . '/app/Views/captures/_tag_dialog.html')
        . (string)file_get_contents($root . '/app/Views/components/_tag_search.html');
    $layout = (string)file_get_contents($root . '/app/Views/layout.html');
    $script = (string)file_get_contents($root . '/public/assets/js/capture-tags.js');
    $controller = (string)file_get_contents($root . '/app/Controllers/Web/TagController.php');
    $repository = (string)file_get_contents($root . '/app/Repositories/TagRepository.php');
    $style = (string)file_get_contents($root . '/public/assets/css/capture-detail.css');

    foreach (['<details class="extracted-text-card">','data-capture-field="extracted_text"','data-open-tag-dialog','glyph-tag','data-heading-tags','data-heading-tag-id'] as $required) {
        if (!str_contains($detail, $required)) {
            throw new RuntimeException('Capture detail refinement is incomplete: ' . $required);
        }
    }
    if (str_contains($detail, 'capture-tags-panel')) {
        throw new RuntimeException('The old inline tag panel remains');
    }
    foreach (['data-tag-dialog','data-tag-filter','data-tag-options','data-assigned-tags','data-remove-tag','data-add-tag'] as $required) {
        if (!str_contains($dialog, $required)) {
            throw new RuntimeException('Tag dialog is incomplete: ' . $required);
        }
    }
    foreach (['<datalist', 'name="name"', 'Find or create'] as $removed) {
        if (str_contains($dialog, $removed)) {
            throw new RuntimeException('The tag filter still creates or suggests values: ' . $removed);
        }
    }
    foreach (['enableTagDialog','_tag_dialog.html'] as $required) {
        if (!str_contains($detail . $layout, $required)) {
            throw new RuntimeException('Tag dialog is not enabled: ' . $required);
        }
    }
    foreach (['dialog.showModal()', "input.value = ''", 'input?.focus()', 'renderTag(json.tag)', 'option.remove()', 'window.Catch?.notify', 'data-heading-tag-id', 'initTagSearch', "data.set('tag_id'"] as $required) {
        if (!str_contains($script, $required)) {
            throw new RuntimeException('Tag dialog behavior is incomplete: ' . $required);
        }
    }
    if (!str_contains($controller, "\$_POST['tag_id']") || !str_contains($repository, 'function assign')) {
        throw new RuntimeException('Existing tags cannot be assigned by id');
    }
    foreach (['.extracted-text-card','.tag-dialog-field','.tag-dialog-section','.tag-dialog-options','.tag-dialog-option'] as $required) {
        if (!str_contains($style, $required)) {
            throw new RuntimeException('Capture detail styling is incomplete: ' . $required);
        }
    }
});
$test('Attachment playback supports byte ranges and bypasses the service worker', function () use ($root) {
    $cases = [
        ['bytes=0-1', 100, ['start' => 0, 'end' => 1, 'length' => 2]],
        ['bytes=10-', 100, ['start' => 10, 'end' => 99, 'length' => 90]],
        ['bytes=-10', 100, ['start' => 90, 'end' => 99, 'length' => 10]],
        ['bytes=0-999', 100, ['start' => 0, 'end' => 99, 'length' => 100]],
    ];
    foreach ($cases as [$header, $size, $expected]) {
        if (Catch\Http\ByteRange::parse($header, $size) !== $expected) {
            throw new RuntimeException('Byte range was parsed incorrectly: ' . $header);
        }
    }
    if (Catch\Http\ByteRange::parse(null, 100) !== null) {
        throw new RuntimeException('A missing Range header should request the full file');
    }
    foreach (['bytes=100-101', 'bytes=20-10', 'bytes=0-1,5-6', 'bytes=-0'] as $header) {
        try {
            Catch\Http\ByteRange::parse($header, 100);
            throw new RuntimeException('Invalid byte range was accepted: ' . $header);
        } catch (InvalidArgumentException) {
            // Expected.
        }
    }

    $controller = (string)file_get_contents($root . '/app/Controllers/Web/CaptureController.php');
    foreach (['Accept-Ranges: bytes', 'Content-Range: bytes */', 'http_response_code(206)', "'audio/mp4'"] as $required) {
        if (!str_contains($controller, $required)) {
            throw new RuntimeException('Attachment streaming is incomplete: ' . $required);
        }
    }
    $worker = (string)file_get_contents($root . '/public/service-worker.js');
    foreach (["url.pathname.startsWith('/attachments/')", "request.destination==='audio'", "request.destination==='video'"] as $required) {
        if (!str_contains($worker, $required)) {
            throw new RuntimeException('Media requests are still intercepted: ' . $required);
        }
    }
});
$test('Trash is timestamp-based, recoverable, and expires after 30 days', function () use ($root) {
    $migration = (string)file_get_contents($root . '/database/migrations/006_capture_trash.sql');
    $repository = (string)file_get_contents($root . '/app/Repositories/CaptureRepository.php');
    $controller = (string)file_get_contents($root . '/app/Controllers/Web/CaptureController.php');
    $view = (string)file_get_contents($root . '/app/Views/captures/index.html');
    foreach (["status='archived'","ENUM('inbox','archived')",'idx_captures_user_deleted'] as $required) {
        if (!str_contains($migration, $required)) {
            throw new RuntimeException('Trash migration is incomplete: ' . $required);
        }
    }
    foreach (['listTrash','trashMany','restore','expiredTrashIds','DATE_SUB(UTC_TIMESTAMP(6), INTERVAL','deleted_at IS NOT NULL'] as $required) {
        if (!str_contains($repository, $required)) {
            throw new RuntimeException('Trash repository behavior is incomplete: ' . $required);
        }
    }foreach (['purgeExpiredTrash','purgeCaptures','Move to Trash','30 days'] as $required) {
        if (!str_contains($controller . $view, $required)) {
            throw new RuntimeException('Trash lifecycle or UI is incomplete: ' . $required);
        }
    }
});
$test('Capture detail supports quiet in-place editing and global request progress', function () use ($root) {
    $application = (string)file_get_contents($root . '/app/Core/Application.php');
    $repository = (string)file_get_contents($root . '/app/Repositories/CaptureRepository.php');
    $view = (string)file_get_contents($root . '/app/Views/captures/show.html');
    $editing = (string)file_get_contents($root . '/public/assets/js/capture-edit.js');
    $progress = (string)file_get_contents($root . '/public/assets/js/request-progress.js');
    $style = (string)file_get_contents($root . '/public/assets/css/capture-detail.css');
    if (!str_contains($application, 'POST /captures/@id') || !str_contains($repository, 'updateEditableField')) {
        throw new RuntimeException('Capture update endpoint is missing');
    }foreach (['data-capture-field="title"','data-capture-field="text"','data-capture-field="extracted_text"','data-capture-field="url"'] as $required) {
        if (!str_contains($view, $required)) {
            throw new RuntimeException('Editable detail field is missing: ' . $required);
        }
    }foreach (["event.key === 'Enter'",'addEventListener(\'blur\'','fetch(`/captures/','setValue(element, before)'] as $required) {
        if (!str_contains($editing, $required)) {
            throw new RuntimeException('In-place save behavior is incomplete: ' . $required);
        }
    }foreach (['initialValueOf', "clone.querySelectorAll('br')", 'clone.textContent'] as $required) {
        if (!str_contains($editing, $required)) {
            throw new RuntimeException('Hidden editable fields lose their initial value: ' . $required);
        }
    }$compactStyle = preg_replace('/\s+/', '', $style);
    if (!str_contains($progress, 'window.fetch=async') || !str_contains($compactStyle, 'position:fixed;inset:00auto') || !str_contains($compactStyle, 'height:4px')) {
        throw new RuntimeException('Global async progress indicator is incomplete');
    }
    if (!str_contains($compactStyle, '.capture-editable.prose[data-markup]a{cursor:pointer}')) {
        throw new RuntimeException('Links inside editable capture prose do not advertise navigation');
    }
});
$test('Devices group clients while client details retain capture history', function () use ($root) {
    $devices = (string)file_get_contents($root . '/app/Repositories/DeviceRepository.php');
    $captures = (string)file_get_contents($root . '/app/Repositories/CaptureRepository.php');
    $controller = (string)file_get_contents($root . '/app/Controllers/Web/DeviceController.php');
    $index = (string)file_get_contents($root . '/app/Views/devices/index.html')
        . (string)file_get_contents($root . '/app/Views/devices/_table.html');
    $detail = (string)file_get_contents($root . '/app/Views/clients/show.html');
    foreach (['capture_count','capture_last_used_at','MAX(c.created_at)'] as $required) {
        if (!str_contains($devices, $required)) {
            throw new RuntimeException('Device summary query is incomplete: ' . $required);
        }
    }if (!str_contains($captures, 'listByClient') || !str_contains($controller, 'listByClient')) {
        throw new RuntimeException('Client capture history query is missing');
    }foreach (['capture_count','last_seen_at','device.clients'] as $required) {
        if (!str_contains($index, $required)) {
            throw new RuntimeException('Device list summary is missing: ' . $required);
        }
    }if (!str_contains($detail, 'Captures from this client')) {
        throw new RuntimeException('Client detail capture history is missing');
    }
});
$test('Add to Catch routes every capture source through its existing setup mechanism', function () use ($root) {
    $application = (string)file_get_contents($root . '/app/Core/Application.php');
    $controller = (string)file_get_contents($root . '/app/Controllers/Web/DeviceController.php');
    $view = (string)file_get_contents($root . '/app/Views/devices/new.html');
    $library = (string)file_get_contents($root . '/app/Views/devices/shortcuts.html');
    $detail = (string)file_get_contents($root . '/app/Views/clients/show.html');
    $script = (string)file_get_contents($root . '/public/assets/js/devices.js');
    $styles = (string)file_get_contents($root . '/public/assets/css/devices.css');
    $manifest = json_decode((string)file_get_contents($root . '/public/manifest.webmanifest'), true, 512, JSON_THROW_ON_ERROR);
    foreach (['name="catch_source" value="phone"','name="catch_source" value="computer"',
        'name="catch_source" value="email"','name="catch_source" value="automation"','data-result="shortcut"',
        'data-result="pwa"','data-result="extension"','data-result="web"','data-result="email"',
        'data-result="cli"','data-result="api"','glyph-mail','glyph-brand-chrome','glyph-brand-firefox',
        'glyph-brand-windows','glyph-brand-linux','glyph-app','iPhone / iPad','Standalone browser app'] as $required) {
        if (!str_contains($view, $required)) {
            throw new RuntimeException('Add to Catch choice or result is missing: ' . $required);
        }
    }
    foreach (["'shortcut'","'api'",'$clientType'] as $required) {
        if (!str_contains($controller, $required)) {
            throw new RuntimeException('Device creation no longer preserves a setup client: ' . $required);
        }
    }
    foreach (['data-shortcut-platform','beforeinstallprompt','navigator.maxTouchPoints','data-extension-store'] as $required) {
        if (!str_contains($view . $script, $required)) {
            throw new RuntimeException('Adaptive setup behavior is missing: ' . $required);
        }
    }
    foreach (['setup-progress','question-help','value="ipados"'] as $removed) {
        if (str_contains($view, $removed)) {
            throw new RuntimeException('Removed setup noise returned: ' . $removed);
        }
    }
    foreach (['choice-arrow'] as $removed) {
        if (str_contains($view, $removed)) {
            throw new RuntimeException('Removed method decoration returned: ' . $removed);
        }
    }
    foreach (['/clients/shortcuts','Catch Setup','How to use it','@shortcutUrl'] as $required) {
        if (!str_contains($application . $controller . $view . $library, $required)) {
            throw new RuntimeException('Shortcut library is incomplete: ' . $required);
        }
    }
    if (strpos($application, 'GET /clients/shortcuts') > strpos($application, 'GET /clients/@client')) {
        throw new RuntimeException('Shortcut library route must precede the catch-all device route');
    }
    foreach (['visibleMethods.length===1','methodStep.hidden=true'] as $required) {
        if (!str_contains($script, $required)) {
            throw new RuntimeException('Single-method setup is not skipped: ' . $required);
        }
    }
    $compactStyles = preg_replace('/\s+/', '', $styles);
    if (preg_match('/\.platform-label[^\{]*\{[^\}]*font-weight:/', $compactStyles)) {
        throw new RuntimeException('Platform icon must not set font-weight');
    }
    if (!str_contains($compactStyles, 'background:transparent;color:var(--text);font-size:28px')) {
        throw new RuntimeException('Chooser icons regained their square backgrounds');
    }
    if (($manifest['share_target']['action'] ?? null) !== '/share' || !str_contains($detail, '@apiPairUrl')) {
        throw new RuntimeException('PWA sharing or API pairing setup is incomplete');
    }
});
$test('PWA share targets stage originals and open a dedicated processing route', function () use ($root) {
    $manifest = json_decode((string) file_get_contents($root . '/public/manifest.webmanifest'), true, 512, JSON_THROW_ON_ERROR);
    $worker = (string) file_get_contents($root . '/public/service-worker.js');
    $application = (string) file_get_contents($root . '/app/Core/Application.php');
    $view = (string) file_get_contents($root . '/app/Views/share/index.html');
    $script = (string) file_get_contents($root . '/public/assets/js/share-target.js');
    $style = (string) file_get_contents($root . '/public/assets/css/share-target.css');
    $sync = (string) file_get_contents($root . '/public/assets/js/sync-manager.js');
    $params = $manifest['share_target']['params'] ?? [];

    if (
        ($manifest['share_target']['method'] ?? null) !== 'POST'
        || ($manifest['share_target']['enctype'] ?? null) !== 'multipart/form-data'
        || ($params['files'][0]['name'] ?? null) !== 'files'
    ) {
        throw new RuntimeException('The manifest does not declare a multipart share receiver');
    }
    foreach (['image/*','audio/*','application/pdf','text/plain'] as $mime) {
        if (!in_array($mime, $params['files'][0]['accept'] ?? [], true)) {
            throw new RuntimeException('The share target is missing ' . $mime);
        }
    }
    foreach (['POST /share','GET /share','shareTarget'] as $required) {
        if (!str_contains($application, $required)) {
            throw new RuntimeException('The dedicated share route is incomplete: ' . $required);
        }
    }
    foreach (['share-targets','stageShare','Response.redirect','request.formData()'] as $required) {
        if (!str_contains($worker, $required)) {
            throw new RuntimeException('Offline share staging is incomplete: ' . $required);
        }
    }
    foreach (['Processing capture','data-share-status','prefers-reduced-motion'] as $required) {
        if (!str_contains($view . $script . $style, $required)) {
            throw new RuntimeException('The share processing state is incomplete: ' . $required);
        }
    }
    foreach (['app.debug','module.timeout','queue.lookup.start','capture.request.start','timed out after'] as $required) {
        if (!str_contains($view . $script, $required)) {
            throw new RuntimeException('The debug-only share trace is incomplete: ' . $required);
        }
    }
    foreach (['catch-shell-v85','share-target.js?v=3','db.js?v=2','sync-manager.js?v=2'] as $required) {
        if (!str_contains($worker, $required)) {
            throw new RuntimeException('The share diagnostic cache refresh is incomplete: ' . $required);
        }
    }
    foreach (['saveSharedCapture','client_capture_id','attachments[]'] as $required) {
        if (!str_contains($sync, $required)) {
            throw new RuntimeException('Queued share synchronization is incomplete: ' . $required);
        }
    }
});
$test('Physical device, operating system, and client icons remain distinct', function () use ($root) {
    $migration = (string)file_get_contents($root . '/database/migrations/008_device_types.sql') . (string)file_get_contents($root . '/database/migrations/009_refine_device_type_guesses.sql');
    $identityMigration = (string)file_get_contents($root . '/database/migrations/021_client_identity.sql');
    $repository = (string)file_get_contents($root . '/app/Repositories/DeviceRepository.php');
    $controller = (string)file_get_contents($root . '/app/Controllers/Web/DeviceController.php');
    $index = (string)file_get_contents($root . '/app/Views/devices/index.html')
        . (string)file_get_contents($root . '/app/Views/devices/_table.html');
    $detail = (string)file_get_contents($root . '/app/Views/clients/show.html');
    $edit = (string)file_get_contents($root . '/app/Views/clients/edit.html');
    $viewModel = (string)file_get_contents($root . '/app/Core/View.php');
    foreach (["ENUM('laptop','phone','pc','tablet')","DEFAULT 'pc'",'%iphone%',"'%ipad%'"] as $required) {
        if (!str_contains($migration, $required)) {
            throw new RuntimeException('Device type migration is incomplete: ' . $required);
        }
    }
    foreach (['deviceType(', 'clientIdentity(', 'client_icon = :client_icon', 'os = :os'] as $required) {
        if (!str_contains($repository, $required)) {
            throw new RuntimeException('Client identity inference or update is missing: ' . $required);
        }
    }foreach (['ADD COLUMN os', 'ADD COLUMN client_icon', 'brand-chrome', 'brand-firefox'] as $required) {
        if (!str_contains($identityMigration, $required)) {
            throw new RuntimeException('Client identity migration is incomplete: ' . $required);
        }
    }foreach (["\$_POST['client_app']", "\$_POST['os']", "\$_POST['physical_device_id']"] as $required) {
        if (!str_contains($controller, $required)) {
            throw new RuntimeException('Client identity is not accepted by the rename action: ' . $required);
        }
    }
    foreach (['glyph-{{ @device.view.deviceType }}','glyph-{{ @client.view.osIcon }}','glyph-{{ @client.view.clientIcon }}','device-client-row','capture_count'] as $required) {
        if (!str_contains($index, $required)) {
            throw new RuntimeException('Device list type or usage UI is incomplete: ' . $required);
        }
    }foreach (['name="client_app"','Chrome extension','Firefox add-on','Installed Catch app','Other browser','name="os"','Physical device'] as $required) {
        if (!str_contains($edit . $viewModel, $required)) {
            throw new RuntimeException('Client detail identity UI is incomplete: ' . $required);
        }
    }foreach (['Client details','Browser version','Active sessions','Captures from this client'] as $required) {
        if (!str_contains($detail, $required)) {
            throw new RuntimeException('Client detail facts are incomplete: ' . $required);
        }
    }
    foreach (['current-client-label', '@client.current', 'client-overview-actions'] as $required) {
        if (!str_contains($detail . $controller, $required)) {
            throw new RuntimeException('Current-client header state is incomplete: ' . $required);
        }
    }
});
$test('Web client identity survives login sessions in a durable cookie', function () use ($root) {
    $application = (string) file_get_contents($root . '/app/Core/Application.php');
    $controller = (string) file_get_contents($root . '/app/Controllers/Web/DeviceController.php');
    foreach (["\$_COOKIE['catch_client_id']", 'rememberWebClient', "'httponly' => true", "'samesite' => 'Lax'", '400 * 24 * 60 * 60'] as $required) {
        if (!str_contains($application, $required)) {
            throw new RuntimeException('Durable web-client cookie is incomplete: ' . $required);
        }
    }
    if (!str_contains($controller, "setcookie('catch_client_id', ''")) {
        throw new RuntimeException('Removing the current client does not clear its durable cookie');
    }
});
$test('PHP sessions are database-backed and associated with the current client', function () use ($root) {
    $migration = (string) file_get_contents($root . '/database/migrations/022_database_sessions.sql');
    $handler = (string) file_get_contents($root . '/app/Core/DatabaseSessionHandler.php');
    $application = (string) file_get_contents($root . '/app/Core/Application.php');
    $repository = (string) file_get_contents($root . '/app/Repositories/DeviceRepository.php');
    $detail = (string) file_get_contents($root . '/app/Views/clients/show.html');

    foreach (['CREATE TABLE catch_sessions', 'client_id CHAR(36)', 'payload MEDIUMBLOB', 'expires_at DATETIME(6)'] as $required) {
        if (!str_contains($migration, $required)) {
            throw new RuntimeException('Database session migration is incomplete: ' . $required);
        }
    }
    foreach (['implements SessionHandlerInterface, SessionUpdateTimestampHandlerInterface', 'LIFETIME_SECONDS = 7 * 24 * 60 * 60', "sessionUuid('catch_web_client_id')", 'ON DUPLICATE KEY UPDATE', 'updateTimestamp', 'expires_at=:expires'] as $required) {
        if (!str_contains($handler, $required)) {
            throw new RuntimeException('Database session handler is incomplete: ' . $required);
        }
    }
    if (!str_contains($application, 'new DatabaseSessionHandler')
        || !str_contains($application, "ini_set('session.gc_maxlifetime', (string) DatabaseSessionHandler::LIFETIME_SECONDS)")
        || !str_contains($application, "'lifetime' => DatabaseSessionHandler::LIFETIME_SECONDS")
        || str_contains($application, 'session_save_path')) {
        throw new RuntimeException('Application does not exclusively register database sessions');
    }
    if (!str_contains($application, 'setcookie(session_name(), session_id(), [')
        || !str_contains($application, "'expires' => time() + DatabaseSessionHandler::LIFETIME_SECONDS")) {
        throw new RuntimeException('The browser session cookie does not renew its seven-day inactivity window');
    }
    foreach (['sessionsForClient', 'catch_sessions', 'expires_at>UTC_TIMESTAMP(6)'] as $required) {
        if (!str_contains($repository, $required)) {
            throw new RuntimeException('Client session lookup is incomplete: ' . $required);
        }
    }
    foreach (['<h2>Sessions</h2>', 'Current session', '@session.ip_address'] as $required) {
        if (!str_contains($detail, $required)) {
            throw new RuntimeException('Client session table is incomplete: ' . $required);
        }
    }
});
$test('Login rotation uses the same host-only cookie as session renewal', function () use ($root) {
    if (!in_array('sqlite', PDO::getAvailableDrivers(), true)) {
        return;
    }
    $process = proc_open([PHP_BINARY, $root . '/tests/session-cookie.php'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    if (!is_resource($process)) {
        throw new RuntimeException('Could not start session cookie regression test.');
    }
    $output = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    if (proc_close($process) !== 0) {
        throw new RuntimeException(trim($output));
    }
    $cgi = PHP_BINDIR . '/php-cgi' . (PHP_OS_FAMILY === 'Windows' ? '.exe' : '');
    if (!is_file($cgi)) {
        return;
    }
    $process = proc_open([$cgi, '-f', $root . '/tests/session-cookie.php'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, array_merge(getenv(), ['REDIRECT_STATUS' => '1', 'REQUEST_METHOD' => 'GET']));
    if (!is_resource($process)) {
        throw new RuntimeException('Could not start HTTP session cookie regression test.');
    }
    $response = stream_get_contents($pipes[1]);
    $errors = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    if (proc_close($process) !== 0 || $errors !== '') {
        throw new RuntimeException('HTTP session cookie fixture failed.');
    }
    preg_match_all('/^Set-Cookie: catch_session=([^;\r\n]+)([^\r\n]*)/mi', $response, $cookies, PREG_SET_ORDER);
    preg_match('/^X-Test-Session: ([a-f0-9]+)/mi', $response, $expected);
    $active = $expired = false;
    foreach ($cookies as $cookie) {
        if (hash('sha256', $cookie[1]) === ($expected[1] ?? '') && !str_contains(strtolower($cookie[2]), 'domain=')) {
            $active = true;
        }
        if ($cookie[1] === 'deleted' && str_contains(strtolower($cookie[2]), 'domain=catch.test') && str_contains($cookie[2], 'Max-Age=0')) {
            $expired = true;
        }
    }
    if (!$active || !$expired) {
        throw new RuntimeException('HTTP response must retain the rotated host-only cookie and expire the legacy domain cookie.');
    }
});
$test('Requested interface icons and danger outline are used consistently', function () use ($root) {
    $capture = (string)file_get_contents($root . '/app/Views/captures/show.html');
    $inbox = (string)file_get_contents($root . '/app/Views/captures/index.html');
    $views = '';
    foreach (glob($root . '/app/Views/*/*.html') as $path) {
        $views .= (string)file_get_contents($path);
    }foreach (['glyph-action','glyph-tag','glyph-move'] as $required) {
        if (!str_contains($capture, $required)) {
            throw new RuntimeException('Capture detail action icon is missing: ' . $required);
        }
    }foreach (['glyph-inbox','glyph-archive','glyph-trash'] as $required) {
        if (!str_contains($inbox, $required)) {
            throw new RuntimeException('Capture tab icon is missing: ' . $required);
        }
    }if (preg_match('/button-danger(?!-outline)/', $views)) {
        throw new RuntimeException('A filled danger button remains');
    }
});
$test('Scrolling remains browser-native and progress uses the primary color', function () use ($root) {
    $layout = (string)file_get_contents($root . '/app/Views/layout.html');
    $app = (string)file_get_contents($root . '/public/assets/js/app.js');
    $appStyle = (string)file_get_contents($root . '/public/assets/css/app.css');
    $mobileNavigation = (string)file_get_contents($root . '/public/assets/js/mobile-navigation.js');
    $style = (string)file_get_contents($root . '/public/assets/css/capture-detail.css');
    if (str_contains($layout . $app, 'page-scrollbar')) {
        throw new RuntimeException('Custom page scrolling is still installed');
    }$compactStyle = preg_replace('/\s+/', '', $style);
    if (!str_contains($compactStyle, 'background:var(--primary)')) {
        throw new RuntimeException('Request progress does not use the primary color');
    }
    foreach (['width: 1px', 'height: 1px', 'clip: rect(0 0 0 0)'] as $required) {
        if (!str_contains($appStyle, $required)) {
            throw new RuntimeException('The inbox file input can widen the mobile viewport: ' . $required);
        }
    }
    foreach (['downwardTravel += delta', 'upwardTravel -= delta', 'downwardTravel >= HIDE_DISTANCE', 'upwardTravel >= SHOW_DISTANCE', "mobileNavHidden = 'true'"] as $required) {
        if (!str_contains($mobileNavigation, $required)) {
            throw new RuntimeException('The mobile navigation does not respond to accumulated scroll direction: ' . $required);
        }
    }
    if (str_contains($mobileNavigation, 'atBottom')) {
        throw new RuntimeException('The mobile navigation still depends on reaching the document end');
    }
});
$test('View data can expose capture status without colliding with the HTTP status', function () use ($root) {
    $view = (string)file_get_contents($root . '/app/Core/View.php');
    if (!str_contains($view, 'int $httpStatus = 200') || !str_contains($view, 'http_response_code($httpStatus)')) {
        throw new RuntimeException('View status data is still shadowed by the response parameter');
    }
});
$test('Views use only Fat-Free HTML templates', function () use ($root) {
    $renderer = (string) file_get_contents($root . '/app/Core/View.php');
    if (!str_contains($renderer, "\\Template::instance()->render('layout.html'")
        || str_contains($renderer, 'require $this->path')) {
        throw new RuntimeException('The view renderer does not use the Fat-Free template engine');
    }

    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/app/Views'));
    foreach ($files as $file) {
        if (!$file->isFile()) {
            continue;
        }
        if ($file->getExtension() !== 'html') {
            throw new RuntimeException('Non-HTML view remains: ' . $file->getFilename());
        }
        if (str_contains((string) file_get_contents($file->getPathname()), '<?')) {
            throw new RuntimeException('PHP tag remains in view: ' . $file->getFilename());
        }
    }
});
$test('Debug capture logging is bounded, redacted, and device scoped', function () use ($root) {
    $migration = (string) file_get_contents($root . '/database/migrations/010_capture_debug_requests.sql');
    $service = (string) file_get_contents($root . '/app/Services/CaptureDebugService.php');
    $api = (string) file_get_contents($root . '/app/Controllers/Api/CaptureController.php');
    $device = (string) file_get_contents($root . '/app/Controllers/Web/DeviceController.php');
    $view = (string) file_get_contents($root . '/app/Views/devices/_debug_requests.html');

    foreach (['user_id', 'device_id', 'token_id', 'parameters_json', 'files_json', 'remote_ip', 'verdict'] as $required) {
        if (!str_contains($migration, $required)) {
            throw new RuntimeException('Debug request migration is incomplete: ' . $required);
        }
    }

    foreach (['app.debug', 'isSensitiveKey', 'MAX_STRING_LENGTH', 'unset($request)'] as $required) {
        if (!str_contains($service, $required)) {
            throw new RuntimeException('Debug request storage is not safely bounded: ' . $required);
        }
    }

    foreach (['/api/shortcut/captures', '/api/v1/captures', 'rejected_validation', 'rejected_server_error'] as $required) {
        if (!str_contains($api, $required)) {
            throw new RuntimeException('Capture request instrumentation is incomplete: ' . $required);
        }
    }

    if (!str_contains($device, 'forClient') || !str_contains($device, 'debugEnabled')) {
        throw new RuntimeException('Device debug requests are not scoped by the controller');
    }

    foreach (['<details class="debug-request">', 'Server verdict:', 'Token ID', 'Parameters', 'Uploaded files'] as $required) {
        if (!str_contains($view, $required)) {
            throw new RuntimeException('Device debug request UI is incomplete: ' . $required);
        }
    }
});
$test('Capture collections share responsive list and grid presentations', function () use ($root) {
    $repository = (string) file_get_contents($root . '/app/Repositories/CaptureRepository.php');
    $view = (string) file_get_contents($root . '/app/Views/captures/_list.html');
    $item = (string) file_get_contents($root . '/app/Views/captures/_item.html');
    $device = (string) file_get_contents($root . '/app/Views/clients/show.html');
    $style = (string) file_get_contents($root . '/public/assets/css/capture-collection.css');
    $script = (string) file_get_contents($root . '/public/assets/js/capture-view.js');

    if (substr_count($repository, 'visual_attachment_id') < 6) {
        throw new RuntimeException('Every visual capture collection query must expose its best image');
    }

    foreach (['data-capture-collection', 'capture-visual-fallback', 'loading="lazy"', 'capture-item-footer'] as $required) {
        if (!str_contains($view . $item, $required)) {
            throw new RuntimeException('Shared capture collection markup is missing ' . $required);
        }
    }

    foreach (["[data-view='grid']", 'grid-template-columns: repeat(3', 'aspect-ratio: 16 / 9', 'object-fit: cover'] as $required) {
        if (!str_contains($style, $required)) {
            throw new RuntimeException('Capture collection layouts are missing ' . $required);
        }
    }

    if (!str_contains($device, '<include href="captures/_list.html" />')) {
        throw new RuntimeException('Device capture history does not use the shared collection component');
    }

    foreach (['localStorage', 'catch-capture-view', "new Set(['list', 'grid'])", 'dataset.view = view'] as $required) {
        if (!str_contains($script, $required)) {
            throw new RuntimeException('The global capture layout preference is missing ' . $required);
        }
    }
});
$test('Relative capture times update globally and expose full local tooltips', function () use ($root) {
    $view = new Catch\Core\View($root . '/app/Views');
    $now = new DateTimeImmutable('2026-08-12 12:00:00', new DateTimeZone('UTC'));
    $cases = [
        '2026-08-12 11:59:30' => '<1m',
        '2026-08-12 11:35:00' => '25m',
        '2026-08-12 08:00:00' => '4h',
        '2026-08-08 12:00:00' => '4d',
        '2026-06-13 12:00:00' => '2mo',
        '2024-08-12 12:00:00' => '2y',
    ];
    foreach ($cases as $value => $expected) {
        if ($view->relativeTime($value, $now) !== $expected) {
            throw new RuntimeException('Relative time modifier failed for ' . $value);
        }
    }

    $detail = (string) file_get_contents($root . '/app/Views/captures/show.html');
    $collection = (string) file_get_contents($root . '/app/Views/captures/_list.html');
    $collectionItem = (string) file_get_contents($root . '/app/Views/captures/_item.html');
    $script = (string) file_get_contents($root . '/public/assets/js/relative-time.js');
    $style = (string) file_get_contents($root . '/public/assets/css/capture-detail.css');
    foreach (['data-relative-time', 'relativeTime', 'setInterval', '60_000', 'element.title'] as $required) {
        if (!str_contains($detail . $collection . $script, $required)) {
            throw new RuntimeException('Dynamic relative capture time is missing ' . $required);
        }
    }

    foreach (['<details class="capture-metadata">', '<summary>Captured from</summary>', 'capture-heading-number', 'data-heading-tags'] as $required) {
        if (!str_contains($detail, $required)) {
            throw new RuntimeException('Capture detail metadata is incomplete: ' . $required);
        }
    }
    if (str_contains($detail, 'data-title-separator') || str_contains($detail, '<details class="capture-metadata" open')) {
        throw new RuntimeException('Capture detail metadata still uses the old title separator or opens provenance by default');
    }
    if (preg_match('/<h1>(.*?)<\/h1>/s', $detail, $heading) !== 1 || str_contains($heading[1], 'capture-heading-number')) {
        throw new RuntimeException('The capture number is not isolated from the detail title');
    }
    foreach (['.capture-heading-tags:has(a)::before', '.capture-heading-tags:not(:has(a))'] as $required) {
        if (!str_contains($style, $required)) {
            throw new RuntimeException('Capture detail separators do not follow visible metadata: ' . $required);
        }
    }
});
$test('Capture menus and bulk actions expose archive, move, and trash controls', function () use ($root) {
    $application = (string) file_get_contents($root . '/app/Core/Application.php');
    $captureRepository = (string) file_get_contents($root . '/app/Repositories/CaptureRepository.php');
    $collection = (string) file_get_contents($root . '/app/Views/captures/_list.html');
    $collectionItem = (string) file_get_contents($root . '/app/Views/captures/_item.html');
    $menu = (string) file_get_contents($root . '/app/Views/captures/_action_menu.html');
    $moveDialog = (string) file_get_contents($root . '/app/Views/captures/_move_dialog.html');
    $moveScript = (string) file_get_contents($root . '/public/assets/js/capture-move.js');
    $bulk = (string) file_get_contents($root . '/app/Views/captures/index.html');

    foreach (['POST /captures/bulk-archive', 'POST /captures/bulk-delete'] as $required) {
        if (!str_contains($application, $required)) {
            throw new RuntimeException('Bulk action route is missing ' . $required);
        }
    }
    if (!str_contains($captureRepository, 'archiveMany') || !str_contains($captureRepository, 'trashMany')) {
        throw new RuntimeException('Bulk archive or trash persistence is missing');
    }
    foreach (['data-capture-actions', 'data-capture-action-menu', 'glyph-archive', 'glyph-trash'] as $required) {
        if (!str_contains($collection . $collectionItem . $menu . $moveDialog . $bulk, $required)) {
            throw new RuntimeException('Capture action interface is missing ' . $required);
        }
    }
    foreach (['data-move-target="archive"', 'data-move-target="trash"', 'glyph-move', 'openMoveDialog'] as $required) {
        if (!str_contains($moveDialog . $moveScript . $bulk, $required)) {
            throw new RuntimeException('Move destination interface is missing ' . $required);
        }
    }
});
$test('URL captures store immutable WebP preview attachments', function () use ($root) {
    $migration = (string) file_get_contents($root . '/database/migrations/011_link_preview_attachments.sql');
    $remote = (string) file_get_contents($root . '/app/Services/RemoteContentService.php');
    $uploads = (string) file_get_contents($root . '/app/Services/UploadService.php');
    $service = (string) file_get_contents($root . '/app/Services/CaptureService.php');
    $repository = (string) file_get_contents($root . '/app/Repositories/CaptureRepository.php');
    $detail = (string) file_get_contents($root . '/app/Views/captures/show.html');
    $preview = (string) file_get_contents($root . '/app/Views/captures/_link_preview.html');

    foreach (["ENUM('source','preview')", "DEFAULT 'source'", 'idx_attachments_capture_kind'] as $required) {
        if (!str_contains($migration, $required)) {
            throw new RuntimeException('Preview attachment migration is incomplete: ' . $required);
        }
    }

    foreach (['linkPreview', 'thumbnail_url', 'og:image', 'json+oembed', 'previewProvider', 'IMAGE_TYPES', 'imagePayload', 'typeLimits', 'responseType', "in_array(\$page['type'], self::IMAGE_TYPES, true)"] as $required) {
        if (!str_contains($remote, $required)) {
            throw new RuntimeException('Remote preview discovery is incomplete: ' . $required);
        }
    }

    foreach (['storePreview', 'imagecreatefromstring', 'imagecopyresampled', 'imagewebp', "'preview'"] as $required) {
        if (!str_contains($uploads, $required)) {
            throw new RuntimeException('WebP preview generation is incomplete: ' . $required);
        }
    }

    foreach (['refreshLinkPreview', 'link_preview', 'previewStorageNames', 'deletePreviewAttachments'] as $required) {
        if (!str_contains($service . $repository, $required)) {
            throw new RuntimeException('Preview persistence or replacement is incomplete: ' . $required);
        }
    }

    $viewModel = (string) file_get_contents($root . '/app/Core/View.php');
    if (!str_contains($viewModel, "=== 'preview'") || !str_contains($viewModel, "=== 'source'")) {
        throw new RuntimeException('Generated previews are not separated from user attachments');
    }

    foreach (['link-preview-image', 'link-preview-title', 'link-preview-description'] as $required) {
        if (!str_contains($preview, $required)) {
            throw new RuntimeException('Link preview card is incomplete: ' . $required);
        }
    }

    $temporaryPath = sys_get_temp_dir() . '/catch-preview-' . bin2hex(random_bytes(6));
    mkdir($temporaryPath, 0700, true);
    $image = imagecreatetruecolor(1600, 900);
    if ($image === false) {
        throw new RuntimeException('The preview conversion fixture could not be created');
    }
    imagefill($image, 0, 0, imagecolorallocate($image, 244, 166, 0));
    ob_start();
    imagepng($image);
    $png = ob_get_clean();

    try {
        $uploadService = new Catch\Services\UploadService(
            Catch\Core\Config::load($root),
            $temporaryPath,
        );
        $attachment = $uploadService->storePreview(
            is_string($png) ? $png : '',
            '00000000-0000-4000-8000-000000000000',
        );
        $storedPath = $temporaryPath . '/' . $attachment['storage_name'];

        if (
            $attachment['kind'] !== 'preview'
            || $attachment['mime_type'] !== 'image/webp'
            || $attachment['width'] !== 800
            || $attachment['height'] !== 450
            || (new finfo(FILEINFO_MIME_TYPE))->file($storedPath) !== 'image/webp'
        ) {
            throw new RuntimeException('Preview conversion did not produce the bounded WebP attachment');
        }

        $uploadService->remove($attachment['storage_name']);
        @rmdir(dirname($storedPath));
        @rmdir(dirname(dirname($storedPath)));
    } finally {
        @rmdir($temporaryPath);
    }

    if (in_array('sqlite', PDO::getAvailableDrivers(), true)) {
        $database = new PDO('sqlite::memory:');
        $database->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        @$database->sqliteCreateFunction(
            'UTC_TIMESTAMP',
            static fn (): string => '2026-08-12 12:00:00.000000',
            -1,
        );
        $database->exec('PRAGMA foreign_keys = ON');
        $database->exec(<<<'SQL'
            CREATE TABLE catch_captures (
                id TEXT PRIMARY KEY,
                user_id TEXT NOT NULL,
                metadata_json TEXT,
                updated_at TEXT
            );
            CREATE TABLE catch_attachments (
                id TEXT PRIMARY KEY,
                capture_id TEXT NOT NULL,
                kind TEXT NOT NULL DEFAULT 'source',
                original_name TEXT NOT NULL,
                storage_name TEXT NOT NULL,
                mime_type TEXT NOT NULL,
                size_bytes INTEGER NOT NULL,
                width INTEGER,
                height INTEGER,
                checksum TEXT NOT NULL,
                created_at TEXT NOT NULL,
                FOREIGN KEY (capture_id) REFERENCES catch_captures(id) ON DELETE CASCADE
            );
            SQL);
        $database->exec("INSERT INTO catch_captures VALUES ('capture-1','user-1','{}',NULL)");
        $database->exec(<<<'SQL'
            INSERT INTO catch_attachments VALUES
                ('source-1','capture-1','source','recording.m4a','source-file','audio/mp4',12,NULL,NULL,'source-checksum','2026-08-12'),
                ('preview-old','capture-1','preview','link-preview.webp','preview-old-file','image/webp',12,640,360,'old-checksum','2026-08-12')
            SQL);

        $captureRepository = new Catch\Repositories\CaptureRepository($database);
        if ($captureRepository->previewStorageNames('capture-1', 'user-1') !== ['preview-old-file']) {
            throw new RuntimeException('Preview lookup is not scoped to its capture owner');
        }

        $database->beginTransaction();
        $captureRepository->deletePreviewAttachments('capture-1', 'user-1');
        $database->rollBack();
        if ($captureRepository->previewStorageNames('capture-1', 'user-1') !== ['preview-old-file']) {
            throw new RuntimeException('A failed preview replacement did not preserve the old preview');
        }

        $captureRepository->deletePreviewAttachments('capture-1', 'user-1');
        $captureRepository->addAttachment([
            'id' => 'preview-new',
            'capture_id' => 'capture-1',
            'kind' => 'preview',
            'original_name' => 'link-preview.webp',
            'storage_name' => 'preview-new-file',
            'mime_type' => 'image/webp',
            'size_bytes' => 10,
            'width' => 800,
            'height' => 450,
            'checksum' => 'new-checksum',
        ]);
        if ($captureRepository->previewStorageNames('capture-1', 'user-1') !== ['preview-new-file']) {
            throw new RuntimeException('Preview replacement did not store exactly one new preview');
        }
        if ((int) $database->query("SELECT COUNT(*) FROM catch_attachments WHERE kind='source'")->fetchColumn() !== 1) {
            throw new RuntimeException('Preview replacement modified a user source attachment');
        }

        $database->exec("DELETE FROM catch_captures WHERE id='capture-1'");
        if ((int) $database->query('SELECT COUNT(*) FROM catch_attachments')->fetchColumn() !== 0) {
            throw new RuntimeException('Capture deletion did not cascade to source and preview attachments');
        }
    }
});
$test('TikTok caption processing remains due after a link preview completes', function () {
    $url = 'https://vm.tiktok.com/ZN8HVWaDE/';
    $metadata = ['link_preview_fetch' => ['status' => 'complete']];
    if (Catch\Support\CaptureProcessing::nextAt($url, $metadata) !== 0
        || Catch\Support\CaptureProcessing::nextAt('https://www.tiktok.com/@creator', $metadata) !== null) {
        throw new RuntimeException('TikTok video captions are not scheduled independently of previews');
    }

    $captionState = ['tiktok_captions_fetch' => ['status' => 'unavailable']];
    if (Catch\Support\CaptureProcessing::nextAt($url, $metadata + $captionState) !== null) {
        throw new RuntimeException('A completed caption attempt is scheduled again');
    }
});
$test('Link previews are deferred, bounded, and use the social preview identity', function () use ($root) {
    $application = (string) file_get_contents($root . '/app/Core/Application.php');
    $service = (string) file_get_contents($root . '/app/Services/CaptureService.php');
    $remote = (string) file_get_contents($root . '/app/Services/RemoteContentService.php');
    $detail = (string) file_get_contents($root . '/app/Views/captures/show.html');
    $client = (string) file_get_contents($root . '/public/assets/js/capture-preview.js');
    $devices = (string) file_get_contents($root . '/app/Repositories/DeviceRepository.php');
    $collection = (string) file_get_contents($root . '/app/Views/captures/_list.html');
    $collectionItem = (string) file_get_contents($root . '/app/Views/captures/_item.html');

    foreach (['link_preview_fetch', "'status' => 'pending'", 'CaptureProcessing::stageAt', 'fetchState'] as $required) {
        if (!str_contains($service, $required)) {
            throw new RuntimeException('Deferred preview state is incomplete: ' . $required);
        }
    }
    if (!str_contains($application, 'POST /captures/@id/preview')
        || !str_contains($detail, 'data-preview-fetch-due')
        || !str_contains($client, 'requestIdleCallback')) {
        throw new RuntimeException('Detail-triggered preview fetching is incomplete');
    }
    if (!str_contains($remote, "'Discordbot/2.0'") || !str_contains($remote, 'Accept-Language:')) {
        throw new RuntimeException('The social preview request identity is incomplete');
    }
    if (!str_contains($devices, 'ORDER BY COALESCE(t.last_used_at, d.last_seen_at, d.created_at) DESC')) {
        throw new RuntimeException('Devices are not sorted by last use');
    }
    foreach (['glyph-dots-vertical', 'glyph-table', 'glyph-grid'] as $required) {
        if (!str_contains($collection . $collectionItem, $required)) {
            throw new RuntimeException('Capture collection icon is missing: ' . $required);
        }
    }
});
$test('Capture task backlog enhancements remain integrated', function () use ($root) {
    $deviceMigration = (string) file_get_contents($root . '/database/migrations/013_device_client_icons.sql');
    $devices = (string) file_get_contents($root . '/app/Repositories/DeviceRepository.php');
    $cli = (string) file_get_contents($root . '/app/Repositories/CliAuthRepository.php');
    $deviceDetail = (string) file_get_contents($root . '/app/Views/clients/show.html');
    $viewModel = (string) file_get_contents($root . '/app/Core/View.php');
    foreach (["'extension','cli'", "'extension' => 'Browser extension'", "'cli' => 'CLI'"] as $required) {
        if (!str_contains($deviceMigration . $deviceDetail . $viewModel, $required)) {
            throw new RuntimeException('CLI or extension device icon support is incomplete: ' . $required);
        }
    }
    if (!str_contains($devices, 'suggestedClientName') || !str_contains($cli, 'suggestedDeviceName')) {
        throw new RuntimeException('Client-aware suggested device names are missing');
    }

    $repository = (string) file_get_contents($root . '/app/Repositories/CaptureRepository.php');
    $collection = (string) file_get_contents($root . '/app/Views/captures/_list.html');
    $collectionItem = (string) file_get_contents($root . '/app/Views/captures/_item.html');
    $previewClient = (string) file_get_contents($root . '/public/assets/js/capture-preview.js');
    $remote = (string) file_get_contents($root . '/app/Services/RemoteContentService.php');
    $appStoreProvider = (string) file_get_contents($root . '/app/Services/LinkPreview/AppStoreProvider.php');
    if (substr_count($repository, "a.kind IN ('preview', 'source')") < 6) {
        throw new RuntimeException('Source images are not available to every capture collection');
    }
    foreach (['data-preview-fetch-due', 'MAX_COLLECTION_FETCHES', 'IntersectionObserver'] as $required) {
        if (!str_contains($collection . $collectionItem . $previewClient, $required)) {
            throw new RuntimeException('Bounded collection preview fetching is incomplete: ' . $required);
        }
    }
    foreach (['itunes.apple.com/lookup', 'providerPreview', 'artworkUrl512'] as $required) {
        if (!str_contains($remote . $appStoreProvider, $required)) {
            throw new RuntimeException('App Store preview lookup is incomplete: ' . $required);
        }
    }

    $captureController = (string) file_get_contents($root . '/app/Controllers/Web/CaptureController.php');
    $captureIndex = (string) file_get_contents($root . '/app/Views/captures/index.html');
    $captureCreate = (string) file_get_contents($root . '/public/assets/js/capture-create.js');
    foreach (['Request::wantsJson()', "Response::redirect('/inbox')", 'data-capture-form-status', 'new FormData(form)', 'captureCollection?.insert'] as $required) {
        if (!str_contains($captureController . $captureIndex . $captureCreate, $required)) {
            throw new RuntimeException('In-place web capture submission is incomplete: ' . $required);
        }
    }
    $captureActions = (string) file_get_contents($root . '/public/assets/js/capture-actions.js');
    $captureBulk = (string) file_get_contents($root . '/public/assets/js/capture-bulk.js');
    $captureCollection = (string) file_get_contents($root . '/public/assets/js/capture-collection.js');
    foreach (['captureCollection?.transition', "Accept: 'application/json'", 'animateRemoval'] as $required) {
        if (!str_contains($captureActions . $captureBulk . $captureCollection, $required)) {
            throw new RuntimeException('Async capture collection actions are incomplete: ' . $required);
        }
    }

    $debug = (string) file_get_contents($root . '/app/Services/CaptureDebugService.php');
    $captureDetail = (string) file_get_contents($root . '/app/Views/captures/show.html');
    if (!str_contains($debug, 'forCapture') || !str_contains($captureDetail, 'Related debug request')) {
        throw new RuntimeException('Capture detail does not expose its related debug request');
    }

    $editing = (string) file_get_contents($root . '/public/assets/js/capture-edit.js');
    foreach (['data-markup', 'appendInlineMarkup', 'renderMarkup', 'editableMarkupValue', "document.createElement('ul')"] as $required) {
        if (!str_contains($captureDetail . $editing, $required)) {
            throw new RuntimeException('Safe inline-editable markup is incomplete: ' . $required);
        }
    }
});
$test('Account settings and provider adapters remain decoupled', function () use ($root) {
    $application = (string) file_get_contents($root . '/app/Core/Application.php');
    $layout = (string) file_get_contents($root . '/app/Views/layout.html');
    $settings = (string) file_get_contents($root . '/app/Views/account/settings.html');
    $deviceTable = (string) file_get_contents($root . '/app/Views/devices/_table.html');
    $capture = (string) file_get_contents($root . '/app/Views/captures/show.html');
    $remote = (string) file_get_contents($root . '/app/Services/RemoteContentService.php');
    $registry = (string) file_get_contents($root . '/app/Services/LinkPreview/ProviderRegistry.php');

    foreach (['GET /profile', 'GET /settings', 'GET /settings/devices'] as $required) {
        if (!str_contains($application, $required)) {
            throw new RuntimeException('Account route is missing: ' . $required);
        }
    }
    foreach (['data-user-menu', 'Profile', 'Settings', 'data-reload-app', 'Refresh', 'Log out'] as $required) {
        if (!str_contains($layout, $required)) {
            throw new RuntimeException('Account menu is incomplete: ' . $required);
        }
    }
    foreach (['data-theme-select', 'data-capture-view-setting', "@settingsTab=='devices'"] as $required) {
        if (!str_contains($settings, $required)) {
            throw new RuntimeException('Settings interface is incomplete: ' . $required);
        }
    }
    if (!str_contains($deviceTable, 'data-relative-suffix=" ago"')) {
        throw new RuntimeException('Device use time is not relative');
    }
    if (str_contains($capture, '<h2>Content</h2>')) {
        throw new RuntimeException('Removed capture detail copy has returned');
    }
    foreach (['tiktok.com', 'apps.apple.com', 'itunes.apple.com'] as $providerDetail) {
        if (str_contains($remote, $providerDetail)) {
            throw new RuntimeException('Provider detail leaked into the generic preview service: ' . $providerDetail);
        }
    }
    foreach (['TikTokProvider', 'AppStoreProvider'] as $provider) {
        if (!str_contains($registry, $provider)) {
            throw new RuntimeException('Preview provider is not registered: ' . $provider);
        }
    }
});
$test('Email recipients and HTML content are normalized safely', function () {
    $sanitizer = new Catch\Services\EmailContentSanitizer();
    $reader = new Catch\Services\EmailMessageReader($sanitizer);
    $headers = "Delivered-To: ibx-abcdefghijklmnop@catch.sorkos.net\r\n"
        . "To: ibx-abcdefghijklmnopqrstuvwxyz@catch.sorkos.net\r\n"
        . "Cc: ibx-234567abcdefghij@catch.sorkos.net\r\n";
    $addresses = $reader->recipientAddresses($headers, 'catch.sorkos.net');
    if ($addresses !== [
        'ibx-abcdefghijklmnop@catch.sorkos.net',
        'ibx-234567abcdefghij@catch.sorkos.net',
    ]) {
        throw new RuntimeException('Catch recipients were not extracted from delivery headers');
    }

    $text = $sanitizer->htmlToText(<<<'HTML'
        <h2 id="tracked">Hello</h2>
        <p onclick="steal()"><strong>Safe</strong> <a href="https://example.com/path">link</a>
        <a href="javascript:alert(1)">bad link</a></p>
        <ul><li>First</li><li><em>Second</em></li></ul>
        <img src="https://tracker.test/pixel.gif"><script>alert(1)</script>
        HTML);
    foreach (['## Hello', '**Safe**', '[link](https://example.com/path)', '- First', '*Second*'] as $expected) {
        if (!str_contains($text, $expected)) {
            throw new RuntimeException('Sanitized email content lost allowed structure: ' . $expected);
        }
    }
    foreach (['javascript:', 'tracker.test', 'alert(1)', 'onclick', '<img'] as $unsafe) {
        if (str_contains($text, $unsafe)) {
            throw new RuntimeException('Sanitized email content retained unsafe input: ' . $unsafe);
        }
    }

    $newsletter = $sanitizer->htmlToText(
        '<p>Preview&nbsp;&#x2007;&#x034f;&shy;</p>'
        . '<table><tr><td><strong><a href="https://example.com/mens">MENS</a></strong></td><td></td></tr></table>'
        . '<a href="https://tracker.test/click"><img src="pixel.gif"></a>',
    );
    if (!str_contains($newsletter, '**[MENS](https://example.com/mens)**')) {
        throw new RuntimeException('Nested newsletter emphasis and links were not preserved');
    }
    foreach (["\u{2007}", "\u{034F}", "\u{00AD}", ' | ', '[](https://tracker.test'] as $noise) {
        if (str_contains($newsletter, $noise)) {
            throw new RuntimeException('Newsletter layout noise was retained');
        }
    }
});

$test('Email provenance and silent inbox polling are wired through capture details', function () use ($root) {
    $repository = (string) file_get_contents($root . '/app/Repositories/CaptureRepository.php');
    $controller = (string) file_get_contents($root . '/app/Controllers/Web/CaptureController.php');
    $application = (string) file_get_contents($root . '/app/Core/Application.php');
    $detail = (string) file_get_contents($root . '/app/Views/captures/show.html');
    $collection = (string) file_get_contents($root . '/public/assets/js/capture-collection.js');
    foreach (['email_inbox_id', 'catch_email_imports', 'email_inbox_address', 'listNewerInboxCaptures'] as $required) {
        if (!str_contains($repository, $required)) {
            throw new RuntimeException('Capture source lookup is incomplete: ' . $required);
        }
    }
    foreach (['GET /captures/poll', 'public function poll', 'data-capture-poll-url', 'visibilitychange', '45_000'] as $required) {
        if (!str_contains($application . $controller . $detail . $collection . (string) file_get_contents($root . '/app/Views/captures/_list.html'), $required)) {
            throw new RuntimeException('Silent capture polling is incomplete: ' . $required);
        }
    }
    foreach (['@emailInboxId', '@emailInboxName', '@emailInboxAddress', '@emailFromAddress', '/settings/email/'] as $required) {
        if (!str_contains($detail, $required)) {
            throw new RuntimeException('Email inbox provenance is missing: ' . $required);
        }
    }
    if (!str_contains((string) file_get_contents($root . '/public/assets/css/capture-detail.css'), '[data-markup]:focus')) {
        throw new RuntimeException('Raw Markdown editing does not preserve visible line breaks');
    }
    if (str_contains((string) file_get_contents($root . '/public/assets/js/capture-edit.js'), 'normalizeEmailMarkup')) {
        throw new RuntimeException('Email cleanup leaked into the capture display layer');
    }
});
$test('Email inbox addresses are compact and stored for repeated use', function () use ($root) {
    if (!in_array('sqlite', PDO::getAvailableDrivers(), true)) {
        return;
    }
    $database = new PDO('sqlite::memory:');
    $database->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    @$database->sqliteCreateFunction('UTC_TIMESTAMP', static fn (): string => '2026-08-17 12:00:00.000000', -1);
    $database->exec(<<<'SQL'
        CREATE TABLE catch_email_inboxes (
            id TEXT PRIMARY KEY,
            user_id TEXT NOT NULL,
            name TEXT NOT NULL,
            address TEXT NOT NULL UNIQUE,
            created_at TEXT NOT NULL,
            revoked_at TEXT NULL
        )
        SQL);
    $database->exec(<<<'SQL'
        CREATE TABLE catch_email_imports (
            id TEXT PRIMARY KEY,
            inbox_id TEXT NOT NULL,
            capture_id TEXT NOT NULL,
            created_at TEXT NOT NULL
        )
        SQL);
    $repository = new Catch\Repositories\EmailInboxRepository($database, Catch\Core\Config::load($root));
    $first = $repository->create('user-1', 'Receipts');
    $second = $repository->create('user-1');
    if (!preg_match('/^ibx-[a-z2-7]{16}@catch\.sorkos\.net$/', $first['address']) || $first['address'] === $second['address']) {
        throw new RuntimeException('Inbox addresses do not contain independent 80-bit Base32 tokens');
    }
    if (($first['name'] ?? null) !== 'Receipts' || ($second['name'] ?? null) !== 'Catch Mail') {
        throw new RuntimeException('Inbox names are not stored or defaulted correctly');
    }
    $storedQuery = $database->prepare('SELECT address FROM catch_email_inboxes WHERE id=:id');
    $storedQuery->execute(['id' => $first['id']]);
    $stored = (string) $storedQuery->fetchColumn();
    if ($stored !== $first['address']) {
        throw new RuntimeException('The generated inbox address was not stored directly');
    }
    $resolved = $repository->findActiveByAddress($first['address']);
    if (($resolved['user_id'] ?? null) !== 'user-1') {
        throw new RuntimeException('An active inbox address did not resolve');
    }
    $listed = $repository->all('user-1');
    $listedFirst = array_values(array_filter(
        $listed,
        static fn (array $inbox): bool => $inbox['id'] === $first['id'],
    ))[0] ?? null;
    if (($listedFirst['address'] ?? null) !== $first['address']) {
        throw new RuntimeException('The active inbox address cannot be displayed again');
    }
    $repository->revoke($first['id'], 'user-1');
    if ($repository->findActiveByAddress($first['address']) !== null) {
        throw new RuntimeException('A revoked inbox address still resolved');
    }
});
$test('Email importer remains folder-scoped and cron-safe', function () use ($root) {
    $migration = (string) file_get_contents($root . '/database/migrations/014_email_inboxes.sql')
        . (string) file_get_contents($root . '/database/migrations/015_email_inbox_raw_addresses.sql')
        . (string) file_get_contents($root . '/database/migrations/017_email_inbox_names.sql');
    $importer = (string) file_get_contents($root . '/app/Services/EmailImporter.php');
    $runner = (string) file_get_contents($root . '/app/Services/EmailImportRunner.php');
    $cron = (string) file_get_contents($root . '/app/Controllers/Technical/EmailImportController.php');
    $application = (string) file_get_contents($root . '/app/Core/Application.php');
    $config = (string) file_get_contents($root . '/app/Core/Config.php');
    $configExample = (string) file_get_contents($root . '/config/config.example.ini');
    $cli = (string) file_get_contents($root . '/cli/import-mail.php');
    $settings = (string) file_get_contents($root . '/app/Views/account/settings.html');
    $account = (string) file_get_contents($root . '/app/Controllers/Web/AccountController.php');
    $captureRepository = (string) file_get_contents($root . '/app/Repositories/CaptureRepository.php');
    foreach (['catch_email_inboxes', 'address VARCHAR(254)', 'name VARCHAR(120)', 'catch_email_imports', 'message_key_hash'] as $required) {
        if (!str_contains($migration, $required)) {
            throw new RuntimeException('Email migration is missing ' . $required);
        }
    }
    foreach (['DROP COLUMN token_hash', 'ADD COLUMN address VARCHAR(254)'] as $required) {
        if (!str_contains($migration, $required)) {
            throw new RuntimeException('The one-way raw-address migration is missing ' . $required);
        }
    }
    foreach (['mail.imap_folder', 'imap_search', 'imap_mail_move', 'imap_delete', "'source' => 'email'", 'client_capture_id'] as $required) {
        if (!str_contains($importer, $required)) {
            throw new RuntimeException('Email importer is missing ' . $required);
        }
    }
    if (str_contains($importer, 'imap_fetchheader($connection, $uid, FT_UID | FT_PEEK)')) {
        throw new RuntimeException('The header fetch uses body-only FT_PEEK flags');
    }
    foreach (['LOCK_EX | LOCK_NB', 'EmailImporter', 'return null'] as $required) {
        if (!str_contains($runner, $required)) {
            throw new RuntimeException('Concurrent email imports are not locked: ' . $required);
        }
    }
    foreach (['GET /cron/import-mail', '/cron/import-mail', 'EmailImportRunner'] as $required) {
        if (!str_contains($application, $required)) {
            throw new RuntimeException('Technical email import route is missing: ' . $required);
        }
    }
    foreach (['mail.cron_secret', 'hash_equals', "'secret'", "'cron_disabled'", "'unauthorized'", '401'] as $required) {
        if (!str_contains($cron, $required)) {
            throw new RuntimeException('Cron endpoint authentication is incomplete: ' . $required);
        }
    }
    if (!str_contains($config, 'MAIL_CRON_SECRET') || !str_contains($configExample, 'cron_secret = ""')) {
        throw new RuntimeException('Cron secret configuration is incomplete');
    }
    if (!str_contains($cli, 'EmailImportRunner')) {
        throw new RuntimeException('CLI and HTTP imports do not share the runner lock');
    }
    $emailDetail = (string) file_get_contents($root . '/app/Views/email/show.html');
    $emailForm = (string) file_get_contents($root . '/app/Views/email/_form.html');
    foreach (['email-inbox-row', 'data-copy-row', '@inbox.address', 'EmailInboxRepository', 'glyph-mail', 'glyph-vcard', 'listByEmailInbox', 'BEGIN:VCARD', 'PHOTO;ENCODING=b;TYPE=PNG:', "'URL:'", 'emailQrVcard', 'data-qr-base64'] as $required) {
        if (!str_contains($settings . $emailDetail . $emailForm . $account . $cli . $application . $captureRepository, $required)) {
            throw new RuntimeException('Reusable email address UX is missing ' . $required);
        }
    }
    $editing = (string) file_get_contents($root . '/public/assets/js/capture-edit.js');
    foreach (['document.createElement(`h', "document.createElement('ol')", "document.createElement('pre')"] as $required) {
        if (!str_contains($editing, $required)) {
            throw new RuntimeException('Imported email structure is not rendered safely: ' . $required);
        }
    }
});
$test('Inbox captures can be moved to Later and return when due', function () use ($root) {
    $migration = (string) file_get_contents($root . '/database/migrations/016_capture_later.sql');
    $application = (string) file_get_contents($root . '/app/Core/Application.php');
    $controller = (string) file_get_contents($root . '/app/Controllers/Web/CaptureController.php');
    $repository = (string) file_get_contents($root . '/app/Repositories/CaptureRepository.php');
    $detail = (string) file_get_contents($root . '/app/Views/captures/show.html');
    $index = (string) file_get_contents($root . '/app/Views/captures/index.html');
    $menu = (string) file_get_contents($root . '/app/Views/captures/_action_menu.html');
    $dialog = (string) file_get_contents($root . '/app/Views/captures/_later_dialog.html');
    $client = (string) file_get_contents($root . '/public/assets/js/capture-later.js');

    foreach (["ENUM('inbox','later','archived')", 'later_until DATETIME(6)', 'idx_captures_user_later_until'] as $required) {
        if (!str_contains($migration, $required)) {
            throw new RuntimeException('Later migration is incomplete: ' . $required);
        }
    }
    foreach (['POST /captures/@id/later', 'POST /captures/bulk-later', 'laterMany', 'releaseDueLater'] as $required) {
        if (!str_contains($application . $controller . $repository, $required)) {
            throw new RuntimeException('Later workflow is incomplete: ' . $required);
        }
    }
    foreach (['glyph-resubmission', 'data-open-later', 'data-open-bulk-later', 'data-menu-later', 'value="12_hours"', 'value="1_day"', 'value="1_week"', 'type="date"'] as $required) {
        if (!str_contains($detail . $index . $menu . $dialog, $required)) {
            throw new RuntimeException('Later action is missing from a capture surface: ' . $required);
        }
    }
    foreach (['T01:00:00', 'toISOString()', 'captureCollection?.transition'] as $required) {
        if (!str_contains($client, $required)) {
            throw new RuntimeException('Later client behavior is incomplete: ' . $required);
        }
    }

    if (!in_array('sqlite', PDO::getAvailableDrivers(), true)) {
        return;
    }

    $database = new PDO('sqlite::memory:');
    $database->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    @$database->sqliteCreateFunction(
        'UTC_TIMESTAMP',
        static fn (): string => '2026-08-22 12:00:00.000000',
        -1,
    );
    $database->exec(<<<'SQL'
        CREATE TABLE catch_captures (
            id TEXT PRIMARY KEY, user_id TEXT NOT NULL, device_id TEXT, status TEXT NOT NULL,
            archived_at TEXT, later_until TEXT, deleted_at TEXT, created_at TEXT NOT NULL, updated_at TEXT,
            metadata_json TEXT
        );
        CREATE TABLE catch_devices (id TEXT PRIMARY KEY, name TEXT, client_type TEXT);
        CREATE TABLE catch_attachments (
            id TEXT PRIMARY KEY, capture_id TEXT, kind TEXT, mime_type TEXT, created_at TEXT
        );
        CREATE TABLE catch_tags (id TEXT PRIMARY KEY, name TEXT);
        CREATE TABLE catch_capture_tags (capture_id TEXT, tag_id TEXT);
        INSERT INTO catch_captures VALUES
            ('due','user-1',NULL,'later',NULL,'2026-08-22 11:59:00',NULL,'2026-08-20',NULL,'{}'),
            ('future','user-1',NULL,'later',NULL,'2026-08-23 01:00:00',NULL,'2026-08-21',NULL,'{}'),
            ('inbox','user-1',NULL,'inbox',NULL,NULL,NULL,'2026-08-22',NULL,'{}');
        SQL);

    $captures = new Catch\Repositories\CaptureRepository($database);
    if (!$captures->later('inbox', 'user-1', '2026-08-24 01:00:00.000000')) {
        throw new RuntimeException('An inbox capture could not be moved to Later');
    }
    $releaseDue = new ReflectionMethod($captures, 'releaseDueLater');
    $releaseDue->invoke($captures, 'user-1');
    $states = $database->query(
        'SELECT id, status, later_until FROM catch_captures ORDER BY id',
    )->fetchAll(PDO::FETCH_ASSOC);
    $states = array_column($states, null, 'id');
    if (($states['due']['status'] ?? null) !== 'inbox' || ($states['due']['later_until'] ?? null) !== null) {
        throw new RuntimeException('A due Later capture was not restored to a clean inbox state');
    }
    if (($states['future']['status'] ?? null) !== 'later' || ($states['inbox']['status'] ?? null) !== 'later') {
        throw new RuntimeException('A future Later capture became visible before its return time');
    }
});
$test('Targets and ordered actions are wired through settings and captures', function () use ($root) {
    $migration = (string) file_get_contents($root . '/database/migrations/018_targets_actions.sql')
        . (string) file_get_contents($root . '/database/migrations/019_tag_actions.sql');
    $application = (string) file_get_contents($root . '/app/Core/Application.php');
    $settings = (string) file_get_contents($root . '/app/Views/account/settings.html');
    $menu = (string) file_get_contents($root . '/app/Views/captures/_action_menu.html');
    $actionClient = (string) file_get_contents($root . '/public/assets/js/capture-actions.js');
    $executor = (string) file_get_contents($root . '/app/Services/ActionExecutor.php');
    $automationController = (string) file_get_contents($root . '/app/Controllers/Web/AutomationController.php');
    $config = (string) file_get_contents($root . '/app/Core/Config.php');
    $tagViews = (string) file_get_contents($root . '/app/Views/tags/index.html')
        . (string) file_get_contents($root . '/app/Views/tags/edit.html');
    $view = (string) file_get_contents($root . '/app/Core/View.php');

    foreach (['catch_targets', 'catch_actions', 'catch_action_steps', 'config_json', 'position', 'action_id', 'ON DELETE SET NULL'] as $required) {
        if (!str_contains($migration, $required)) {
            throw new RuntimeException('Automation migration is incomplete: ' . $required);
        }
    }
    foreach ([
        'GET /settings/targets',
        'GET /settings/targets/@target/edit',
        'POST /actions',
        'GET /actions/new',
        'GET /actions/@action/edit',
        'POST /captures/@id/actions/@action',
        'ActionExecutor',
        'TargetRepository',
    ] as $required) {
        if (!str_contains($application, $required)) {
            throw new RuntimeException('Automation routing is incomplete: ' . $required);
        }
    }
    if (!str_contains($automationController, '$target = $this->targets->find')) {
        throw new RuntimeException('Action creation does not retain the selected target type.');
    }
    foreach (["\$_SESSION['action_form'] = \$form", "'body_template' => (string) (\$_POST['body_template']"] as $required) {
        if (!str_contains($automationController, $required)) {
            throw new RuntimeException('Action validation errors do not preserve the submitted form state.');
        }
    }
    $actionsMethod = substr(
        $automationController,
        (int) strpos($automationController, 'public function actions(): void'),
        (int) strpos($automationController, 'public function createAction(): never')
            - (int) strpos($automationController, 'public function actions(): void'),
    );
    if (str_contains($actionsMethod, "unset(\$_SESSION['action_form'])")) {
        throw new RuntimeException('Rendering the action form prematurely discards its retained state.');
    }
    $actionPages = (string) file_get_contents($root . '/app/Views/actions/index.html')
        . (string) file_get_contents($root . '/app/Views/actions/edit.html');
    foreach ([
        "@settingsTab=='targets'",
        'task:create',
        '/settings/targets/{{ urlencode(@target.id) }}/edit',
        '/actions/{{ urlencode(@action.id) }}/edit',
        'data-menu-custom-action',
        'data-open-action-dialog',
        'data-action-dialog',
        'glyph-action',
        'Run action',
    ] as $required) {
        $actionDialog = (string) file_get_contents($root . '/app/Views/captures/_action_dialog.html');
        if (!str_contains($settings . $actionPages . $menu . $actionDialog . (string) file_get_contents($root . '/app/Views/captures/show.html'), $required)) {
            throw new RuntimeException('Automation UI is incomplete: ' . $required);
        }
    }
    foreach (['send_capture_to_target', 'add_tag', 'archive_capture', 'delete_capture'] as $step) {
        if (!str_contains($executor, $step)) {
            throw new RuntimeException('Action executor is missing step type: ' . $step);
        }
    }
    foreach (['executeForAssignedTag', 'newly_assigned', 'activeExecutions'] as $required) {
        if (!str_contains($executor . (string) file_get_contents($root . '/app/Repositories/TagRepository.php'), $required)) {
            throw new RuntimeException('Tag-triggered actions are incomplete: ' . $required);
        }
    }
    foreach (['name="action_id"', 'newly added to a capture', '@tag.action_name', 'href="/actions"', 'placeholder="research"'] as $required) {
        if (!str_contains($tagViews, $required)) {
            throw new RuntimeException('Tag action settings are incomplete: ' . $required);
        }
    }
    if (str_contains($settings, 'href="/actions"') || !str_contains($actionPages, 'action-delete-form')) {
        throw new RuntimeException('Actions must use their own overview and editor.');
    }
    foreach (['withoutAutocomplete', 'autocomplete="off"', 'form|input|textarea|select'] as $required) {
        if (!str_contains($view, $required)) {
            throw new RuntimeException('Global autocomplete suppression is incomplete: ' . $required);
        }
    }
    foreach (['focusItem', 'tabIndex = -1', "event.key === 'Tab'", 'focusout'] as $required) {
        if (!str_contains($actionClient, $required)) {
            throw new RuntimeException('Capture action menu focus management is incomplete: ' . $required);
        }
    }
    if (!str_contains($config, 'PRSM_BASE_URL') || !str_contains($config, 'PRSM_TLS_VERIFY')) {
        throw new RuntimeException('Prsm configuration is incomplete.');
    }

    $payload = Catch\Services\PrsmTaskClient::taskPayload([
        'title' => str_repeat('ä', 300),
        'text' => 'Remember the full context',
        'url' => 'https://example.com/item',
        'extracted_text' => '',
    ]);
    if (mb_strlen($payload['title']) !== 240 || !str_contains($payload['description'], 'Remember the full context')) {
        throw new RuntimeException('Prsm task payload does not respect the endpoint contract.');
    }

    if (!in_array('sqlite', PDO::getAvailableDrivers(), true)) {
        return;
    }
    $database = new PDO('sqlite::memory:');
    $database->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    @$database->sqliteCreateFunction('UTC_TIMESTAMP', static fn (): string => '2026-08-29 12:00:00.000000', -1);
    $database->exec(<<<'SQL'
        CREATE TABLE catch_targets (
            id TEXT PRIMARY KEY, user_id TEXT NOT NULL, name TEXT NOT NULL, type TEXT NOT NULL,
            config_json TEXT NOT NULL, created_at TEXT NOT NULL, updated_at TEXT NOT NULL
        );
        CREATE TABLE catch_actions (
            id TEXT PRIMARY KEY, user_id TEXT NOT NULL, name TEXT NOT NULL,
            created_at TEXT NOT NULL, updated_at TEXT NOT NULL
        );
        CREATE TABLE catch_action_steps (
            id TEXT PRIMARY KEY, action_id TEXT NOT NULL, position INTEGER NOT NULL,
            type TEXT NOT NULL, config_json TEXT NOT NULL
        );
        CREATE TABLE catch_captures (
            id TEXT PRIMARY KEY, user_id TEXT NOT NULL, deleted_at TEXT NULL
        );
        CREATE TABLE catch_tags (
            id TEXT PRIMARY KEY, user_id TEXT NOT NULL, name TEXT NOT NULL, action_id TEXT NULL,
            created_at TEXT NOT NULL, UNIQUE (user_id, name)
        );
        CREATE TABLE catch_capture_tags (
            capture_id TEXT NOT NULL, tag_id TEXT NOT NULL, PRIMARY KEY (capture_id, tag_id)
        );
        SQL);
    $targets = new Catch\Repositories\TargetRepository(
        $database,
        new Catch\Services\SecretBox(Catch\Core\Config::load($root)),
    );
    $target = $targets->createPrsmTask('user-1', 'secret-token');
    if (isset($target['config']['token']) || !$target['configured']) {
        throw new RuntimeException('Target list leaked or lost its encrypted credential state.');
    }
    $resolved = $targets->find($target['id'], 'user-1', true);
    if (($resolved['config']['token'] ?? null) !== 'secret-token') {
        throw new RuntimeException('Target token could not be decrypted for execution.');
    }
    $targets->updatePrsmTask($target['id'], 'user-1', '');
    $inheritedTarget = $targets->find($target['id'], 'user-1', true);
    if ($inheritedTarget['configured'] || !empty($inheritedTarget['config']['token'])) {
        throw new RuntimeException('A blank Prsm target token should remove the override.');
    }

    $webhook = $targets->createGenericWebhook(
        'user-1',
        'Issue endpoint',
        'https://hooks.example.com/issues',
        'post',
        'api_key',
        'webhook-secret',
        'X-Hook-Key',
    );
    if (
        $webhook['type'] !== 'generic_webhook'
        || ($webhook['config']['method'] ?? null) !== 'POST'
        || isset($webhook['config']['secret_encrypted'])
        || !$webhook['configured']
    ) {
        throw new RuntimeException('Generic webhook target was not stored safely.');
    }
    $resolvedWebhook = $targets->find($webhook['id'], 'user-1', true);
    if (($resolvedWebhook['config']['secret'] ?? null) !== 'webhook-secret') {
        throw new RuntimeException('Webhook secret could not be decrypted for execution.');
    }
    $targets->updateGenericWebhook(
        $webhook['id'],
        'user-1',
        'Renamed endpoint',
        'https://hooks.example.com/updated',
        'PATCH',
        'api_key',
        '',
        'X-Updated-Key',
    );
    $updatedWebhook = $targets->find($webhook['id'], 'user-1', true);
    if (
        ($updatedWebhook['name'] ?? null) !== 'Renamed endpoint'
        || ($updatedWebhook['config']['method'] ?? null) !== 'PATCH'
        || ($updatedWebhook['config']['secret'] ?? null) !== 'webhook-secret'
    ) {
        throw new RuntimeException('Editing an endpoint did not preserve its secret and updated fields.');
    }
    try {
        $targets->createGenericWebhook(
            'user-1',
            'Injected header',
            'https://hooks.example.com/issues',
            'POST',
            'api_key',
            "secret\r\nX-Injected: value",
            'X-Hook-Key',
        );
        throw new RuntimeException('A webhook secret containing a header injection was accepted.');
    } catch (InvalidArgumentException) {
        // Expected.
    }

    $template = Catch\Services\GenericWebhookClient::parseTemplate(<<<'JSON'
        {
          "title": "{{capture.display_title}}",
          "reference": "Catch #{{capture.number}}",
          "tags": "{{capture.tags}}",
          "owner": "{{user.display_name}}",
          "email": "{{user.email}}",
          "empty": "{{capture.url}}"
        }
        JSON);
    $rendered = Catch\Services\GenericWebhookClient::renderTemplate($template, [
        'id' => 'capture-1',
        'catch_number' => 42,
        'title' => 'Ship webhook support',
        'text' => 'Keep arrays typed',
        'url' => null,
        'type' => 'text',
        'source' => 'web',
        'status' => 'inbox',
        'created_at' => '2026-09-10 10:00:00',
        'tags' => [['name' => 'api'], ['name' => 'next']],
        'attachments' => [],
    ], 'https://catch.example.com', true, [
        'display_name' => 'Matt',
        'email' => 'matt@example.com',
    ]);
    if (
        ($rendered['reference'] ?? null) !== 'Catch #42'
        || ($rendered['tags'] ?? null) !== ['api', 'next']
        || ($rendered['owner'] ?? null) !== 'Matt'
        || ($rendered['email'] ?? null) !== 'matt@example.com'
        || array_key_exists('empty', $rendered)
    ) {
        throw new RuntimeException('Webhook variables were not rendered with their JSON types.');
    }
    try {
        Catch\Services\GenericWebhookClient::parseTemplate('{"value":"{{capture.unknown}}"}');
        throw new RuntimeException('Unknown webhook variables were accepted.');
    } catch (InvalidArgumentException) {
        // Expected.
    }
    $plainTemplate = Catch\Services\GenericWebhookClient::parseBodyTemplate(
        "{{capture.display_title}}\n{{capture.content}}",
        'text/plain',
    );
    $multipartTemplate = Catch\Services\GenericWebhookClient::parseBodyTemplate(
        '{"title":"{{capture.display_title}}","tags":"{{capture.tags}}"}',
        'multipart/form-data',
    );
    if (
        !is_string($plainTemplate)
        || ($multipartTemplate['tags'] ?? null) !== '{{capture.tags}}'
        || count(Catch\Services\GenericWebhookClient::contentTypes()) !== 3
    ) {
        throw new RuntimeException('Webhook content types were not parsed correctly.');
    }
    try {
        Catch\Services\GenericWebhookClient::parseBodyTemplate('["value"]', 'multipart/form-data');
        throw new RuntimeException('A multipart list was accepted instead of a field object.');
    } catch (InvalidArgumentException) {
        // Expected.
    }

    $actions = new Catch\Repositories\ActionRepository($database);
    $action = $actions->create('user-1', 'Create task', [
        ['type' => 'send_capture_to_target', 'config' => ['target_id' => $target['id']]],
        ['type' => 'add_tag', 'config' => ['name' => 'prsm']],
        ['type' => 'archive_capture', 'config' => []],
    ]);
    if (
        array_column($action['steps'], 'position') !== [1, 2, 3]
        || !$actions->usesTarget($target['id'], 'user-1')
    ) {
        throw new RuntimeException('Action steps were not stored and returned in order.');
    }
    $updatedAction = $actions->update('user-1-action-does-not-exist', 'user-1', 'No action', [
        ['type' => 'archive_capture', 'config' => []],
    ]);
    if ($updatedAction !== null) {
        throw new RuntimeException('An action belonging to another account could be updated.');
    }
    $updatedAction = $actions->update($action['id'], 'user-1', 'Updated action', [
        ['type' => 'send_capture_to_target', 'config' => ['target_id' => $target['id']]],
        ['type' => 'delete_capture', 'config' => []],
    ]);
    if (($updatedAction['name'] ?? null) !== 'Updated action' || array_column($updatedAction['steps'], 'position') !== [1, 2]) {
        throw new RuntimeException('Action editing did not replace its ordered steps.');
    }
    $database->prepare('INSERT INTO catch_captures (id,user_id,deleted_at) VALUES (:id,:user,NULL)')
        ->execute(['id' => 'capture-1', 'user' => 'user-1']);
    $tags = new Catch\Repositories\TagRepository($database);
    $tag = $tags->create('user-1', 'Automatic', $action['id']);
    $firstAssignment = $tags->assign('capture-1', $tag['id'], 'user-1');
    $secondAssignment = $tags->assign('capture-1', $tag['id'], 'user-1');
    if (
        ($tag['action_id'] ?? null) !== $action['id']
        || empty($firstAssignment['newly_assigned'])
        || !empty($secondAssignment['newly_assigned'])
    ) {
        throw new RuntimeException('Tag actions do not distinguish new assignments from existing tags.');
    }

    $webhookAction = $actions->create('user-1', 'Create issue', [[
        'type' => 'send_capture_to_target',
        'config' => [
            'target_id' => $webhook['id'],
            'content_type' => 'application/json',
            'body_template' => $template,
            'omit_empty' => true,
        ],
    ]]);
    if (
        ($webhookAction['steps'][0]['config']['content_type'] ?? null) !== 'application/json'
        || ($webhookAction['steps'][0]['config']['body_template']['title'] ?? null) !== '{{capture.display_title}}'
    ) {
        throw new RuntimeException('Webhook body template was not persisted on the action step.');
    }
});

$test('Capture collections distinguish the unfiltered list and tagged captures', function () {
    if (!in_array('sqlite', PDO::getAvailableDrivers(), true)) {
        return;
    }
    $db = new PDO('sqlite::memory:', options: [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $db->exec(<<<'SQL'
        CREATE TABLE catch_captures (
            id TEXT PRIMARY KEY, user_id TEXT, client_id TEXT, status TEXT, created_at TEXT, deleted_at TEXT
        );
        CREATE TABLE catch_clients (id TEXT, name TEXT, client_type TEXT);
        CREATE TABLE catch_attachments (id TEXT, capture_id TEXT, kind TEXT, mime_type TEXT, created_at TEXT);
        CREATE TABLE catch_tags (id TEXT, name TEXT);
        CREATE TABLE catch_capture_tags (capture_id TEXT, tag_id TEXT);
        INSERT INTO catch_captures VALUES
            ('one', 'owner', NULL, 'archived', '2026-10-01', NULL),
            ('two', 'owner', NULL, 'archived', '2026-10-02', NULL),
            ('other', 'different-owner', NULL, 'archived', '2026-10-03', NULL),
            ('trashed', 'owner', NULL, 'archived', '2026-10-04', '2026-10-05');
        INSERT INTO catch_tags VALUES ('tag', 'sample');
        INSERT INTO catch_capture_tags VALUES ('one', 'tag'), ('other', 'tag'), ('trashed', 'tag');
        SQL);
    $captures = new Catch\Repositories\CaptureRepository($db);
    if (array_column($captures->list('owner', 'archived'), 'id') !== ['two', 'one']
        || array_column($captures->listByTag('owner', 'tag', 'archived'), 'id') !== ['one']) {
        throw new RuntimeException('Capture collections did not apply the correct classification scope.');
    }
});
$test('Capture filters score positive evidence and exclude prohibited content', function () {
    $filter = Catch\Support\CaptureFilter::draft([
        'name' => 'Workout', 'threshold' => 3, 'tags' => ['fitness'],
        'conditions' => [
            ['field' => 'content', 'operator' => 'starts_with', 'term' => 'Workout', 'weight' => 2],
            ['field' => 'content', 'operator' => 'ends_with', 'term' => 'today', 'weight' => 1],
            ['field' => 'content', 'operator' => 'not_contains', 'term' => 'recipe', 'weight' => 0],
        ],
    ], true);
    $evaluate = static fn (array $capture): array => Catch\Support\CaptureFilter::evaluate($filter, $capture);
    $match = $evaluate(['text' => 'WORKOUT legs today']);
    $below = $evaluate(['text' => 'Workout legs tomorrow']);
    $excluded = $evaluate([
        'text' => 'Workout legs today',
        'metadata' => ['tiktok_captions' => ['text' => 'Recipe']],
    ]);
    if (!$match['applies'] || $match['score'] !== 3 || $below['applies'] || $below['score'] !== 2
        || $excluded['applies'] || !$excluded['excluded'] || $excluded['score'] !== 3
        || !$excluded['conditions'][2]['violated'] || $excluded['conditions'][2]['points'] !== 0) {
        throw new RuntimeException('Filter weights or exclusions were not honored.');
    }
});
$test('Filter metadata exposes the same domain and content values used for matching', function () {
    $capture = [
        'url' => 'https://www.example.test/path',
        'extracted_text' => 'Extracted text',
        'metadata' => [
            'source_domain' => 'referrer.example.test',
            'link_preview' => ['title' => 'Preview title', 'description' => 'Preview description'],
            'tiktok_captions' => ['text' => 'Captions'],
        ],
    ];
    $fields = Catch\Support\CaptureFilter::fieldValues($capture);
    if ($fields['domain'] !== ['www.example.test'] || $fields['content']['Captions'] !== 'Captions'
        || $fields['content']['Extracted text'] !== 'Extracted text') {
        throw new RuntimeException('Unexpected filter field values.');
    }
    unset($capture['url']);
    if (Catch\Support\CaptureFilter::fieldValues($capture)['domain'] !== ['referrer.example.test']) {
        throw new RuntimeException('Filter domain did not fall back to source metadata.');
    }
});
$test('Filter drafts reject unreachable thresholds and short tag names', function () {
    $input = [
        'name' => 'Test', 'threshold' => 2, 'tags' => ['a b'],
        'conditions' => [['field' => 'content', 'operator' => 'contains', 'term' => 'test', 'weight' => 2]],
    ];
    if (Catch\Support\CaptureFilter::draft($input, true)['tags'] !== ['a b']) {
        throw new RuntimeException('A valid two-character tag was rejected.');
    }
    foreach ([
        [array_replace($input, ['threshold' => 3]), 'positive conditions can reach'],
        [array_replace($input, ['tags' => [' x ']]), 'two non-whitespace characters'],
        [array_replace($input, ['tags' => ['   ']]), 'two non-whitespace characters'],
    ] as [$invalid, $message]) {
        try {
            Catch\Support\CaptureFilter::draft($invalid);
        } catch (InvalidArgumentException $error) {
            if (str_contains($error->getMessage(), $message)) {
                continue;
            }
            throw $error;
        }
        throw new RuntimeException('An invalid filter draft was accepted.');
    }
});
$test('Device conditions distinguish the display name from the configured device ID', function () {
    $id = Catch\Core\Id::uuid();
    $capture = ['physical_device_name' => 'Office Laptop', 'physical_device_id' => $id, 'source' => 'ios-shortcut'];
    $input = ['name' => 'Office', 'threshold' => 3, 'tags' => ['office'], 'conditions' => [
        ['field' => 'device', 'operator' => 'starts_with', 'term' => 'office', 'weight' => 1],
        ['field' => 'device', 'operator' => 'is', 'term' => $id, 'weight' => 1],
        ['field' => 'source', 'operator' => 'contains', 'term' => 'ios-shortcut', 'weight' => 1],
    ]];
    $evaluate = static fn (array $input, array $capture): array =>
        Catch\Support\CaptureFilter::evaluate(Catch\Support\CaptureFilter::draft($input, true), $capture);
    if (!$evaluate($input, $capture)['applies']
        || $evaluate($input, array_replace($capture, ['physical_device_id' => Catch\Core\Id::uuid()]))['applies']) {
        throw new RuntimeException('Device identity was inferred from the name or source.');
    }
    $input['conditions'][] = ['field' => 'device', 'operator' => 'is', 'term' => $id, 'weight' => 0, 'exclude' => true];
    $excluded = $evaluate($input, $capture);
    if ($excluded['score'] !== 3 || !$excluded['excluded'] || $excluded['applies']) {
        throw new RuntimeException('The device exclusion failed to veto a match above the threshold.');
    }
});
$test('Empty checks and attachment kinds work without search text', function () {
    $evaluate = static function (string $field, string $operator, array $capture): bool {
        $filter = Catch\Support\CaptureFilter::draft([
            'name' => 'Typed check', 'threshold' => 1, 'tags' => ['test'],
            'conditions' => [['field' => $field, 'operator' => $operator, 'weight' => 1]],
        ], true);
        return Catch\Support\CaptureFilter::evaluate($filter, $capture)['applies'];
    };
    foreach (array_keys(Catch\Support\CaptureFilter::FIELDS) as $field) {
        if (!$evaluate($field, 'is_empty', []) || $evaluate($field, 'is_not_empty', [])) {
            throw new RuntimeException('Missing value did not count as empty: ' . $field);
        }
    }
    $previewOnly = ['attachments' => [['kind' => 'preview', 'mime_type' => 'image/webp']]];
    if (!$evaluate('attachment', 'is_empty', $previewOnly) || $evaluate('attachment', 'is_image', $previewOnly)) {
        throw new RuntimeException('Generated thumbnails were counted as capture attachments.');
    }
    foreach (['is_image' => 'image/png', 'is_audio' => 'audio/mpeg', 'is_file' => 'application/pdf'] as $operator => $mime) {
        $capture = ['attachments' => [['kind' => 'source', 'mime_type' => $mime]]];
        if (!$evaluate('attachment', $operator, $capture) || !$evaluate('attachment', 'is_not_empty', $capture)
            || ($operator !== 'is_file' && $evaluate('attachment', 'is_file', $capture))) {
            throw new RuntimeException('Unexpected classification of ' . $mime);
        }
    }
    if ($evaluate('content', 'is_empty', ['metadata' => ['tiktok_captions' => ['text' => 'Caption']]])) {
        throw new RuntimeException('A populated constituent value was counted as empty.');
    }
    try {
        $evaluate('attachment', 'contains', []);
    } catch (InvalidArgumentException $expected) {
        return;
    }
    throw new RuntimeException('A text comparison was accepted for attachments.');
});
$test('A matching exclusion vetoes independently of the comparison', function () {
    $id = Catch\Core\Id::uuid();
    $input = ['name' => 'Exclusions', 'threshold' => 4, 'tags' => ['test'], 'conditions' => [
        ['field' => 'content', 'operator' => 'not_contains', 'term' => 'recipe', 'weight' => 2],
        ['field' => 'device', 'operator' => 'is_not', 'term' => $id, 'weight' => 2],
        ['field' => 'attachment', 'operator' => 'is_image', 'weight' => 0, 'exclude' => true],
    ]];
    $filter = Catch\Support\CaptureFilter::draft($input, true);
    $evaluate = static fn (array $capture): array => Catch\Support\CaptureFilter::evaluate($filter, $capture);
    $match = $evaluate(['text' => 'workout']);
    $below = $evaluate(['text' => 'recipe', 'physical_device_id' => $id]);
    $blocked = $evaluate(['text' => 'workout', 'attachments' => [['mime_type' => 'image/png']]]);
    if (!$match['applies'] || $match['score'] !== 4 || $below['excluded'] || $below['score'] !== 0
        || !$blocked['excluded'] || $blocked['applies'] || $blocked['score'] !== 4
        || !$blocked['conditions'][2]['matched'] || $blocked['conditions'][2]['points'] !== 0) {
        throw new RuntimeException('An operator still implies exclusion or a matching exclusion did not veto the rule.');
    }
    $legacy = Catch\Support\CaptureFilter::upgradeCondition(
        ['field' => 'device', 'operator' => 'is_not', 'term' => $id, 'weight' => 0],
    );
    if ($legacy['operator'] !== 'is' || !$legacy['exclude']) {
        throw new RuntimeException('A saved device veto would change meaning after the upgrade.');
    }
});
$test('Matching filters are ranked by achieved points, with creation order for ties', function () {
    $make = static fn (string $name, int $points, string $term = 'workout', bool $stop = false): array =>
        Catch\Support\CaptureFilter::draft([
            'name' => $name, 'threshold' => 1, 'tags' => $stop ? [] : ['test'], 'stop_processing' => $stop,
            'conditions' => [['field' => 'content', 'operator' => 'contains', 'term' => $term, 'weight' => $points]],
        ], true);
    $rules = [
        $make('Low', 1), $make('Earlier tie', 2, stop: true), $make('Highest', 3),
        $make('Later tie', 2), $make('Unmatched', 3, 'recipe', true),
    ];
    $matches = Catch\Support\CaptureFilter::rankedMatches($rules, ['text' => 'Today’s workout']);
    if (array_column($matches, 'name') !== ['Highest', 'Earlier tie', 'Later tie', 'Low']
        || !$matches[1]['stop_processing'] || $matches[0]['stop_processing']) {
        throw new RuntimeException('Matching filters or stop markers were not ranked correctly.');
    }
});
$test('Automatic webhook actions require referenced variables before any request', function () use ($root) {
    $webhook = new Catch\Services\GenericWebhookClient(Catch\Core\Config::load($root));
    $target = ['config' => ['url' => 'https://example.invalid/fixture']];
    $step = ['config' => ['body_template' => ['url' => '{{capture.url}}'], 'omit_empty' => true]];
    $request = $webhook->prepare($target, ['url' => 'https://example.invalid/capture'], $step, [], true);
    if (!str_contains($request[3], 'https://example.invalid/capture')) {
        throw new RuntimeException('Resolved URL was missing from the prepared webhook.');
    }
    try {
        $webhook->prepare($target, [], $step, [], true);
    } catch (RuntimeException $error) {
        if (str_contains($error->getMessage(), 'Missing parameters: capture.url')) {
            return;
        }
        throw $error;
    }
    throw new RuntimeException('An unresolved URL was accepted for an automatic webhook.');
});
$test('Custom action inputs retain native types and automatic runs send empty strings', function () use ($root) {
    $choices = [['value' => '0', 'label' => 'None'], ['value' => 'review', 'label' => 'Review']];
    $schema = Catch\Support\ActionInputs::definition([
        ['id' => 1, 'type' => 'text', 'title' => 'Note'],
        ['id' => 2, 'type' => 'number'],
        ['id' => 4, 'type' => 'select', 'options' => $choices],
        ['id' => 5, 'type' => 'multiselect', 'options' => $choices],
    ]);
    $values = Catch\Support\ActionInputs::values($schema, [1 => 'Test note', 2 => 0, 4 => '0', 5 => ['0', 'review']]);
    $target = ['config' => ['url' => 'https://example.com/catch', 'method' => 'POST']];
    $config = Catch\Core\Config::load($root);
    $client = new Catch\Services\GenericWebhookClient($config);
    $step = ['id' => 'test-step', 'config' => [
        'inputs' => $schema,
        'body_template' => $client::parseBodyTemplate(
            '{"note":"{{input.1}}","number":"{{input.2}}","choice":"{{input.4}}","choices":"{{input.5}}","url":"{{capture.url}}"}',
            'application/json',
            $schema,
        ),
        'omit_empty' => true,
    ]];
    $capture = ['id' => 'test-capture'];
    [, , , $manual, $manualHeaders] = $client->prepare($target, $capture, $step, [], inputValues: $values);
    if (json_decode($manual, true) !== ['note' => 'Test note', 'number' => 0, 'choice' => '0', 'choices' => ['0', 'review']]) {
        throw new RuntimeException('JSON action inputs lost their native types.');
    }
    [, , , $automatic, $automaticHeaders] = $client->prepare($target, $capture + ['url' => 'https://example.com'], $step, [], true);
    if (json_decode($automatic, true) !== ['note' => '', 'number' => '', 'choice' => '', 'choices' => '', 'url' => 'https://example.com']) {
        throw new RuntimeException('Automatic action did not send custom inputs as empty strings.');
    }
    $values[1] = 'Changed note';
    [, , , , $changedHeaders] = $client->prepare($target, $capture, $step, [], inputValues: $values);
    if ($manualHeaders === $automaticHeaders || $changedHeaders === $manualHeaders) {
        throw new RuntimeException('Different manual inputs must have distinct idempotency keys.');
    }

    $step['config']['content_type'] = 'text/plain';
    $step['config']['body_template'] = $client::parseBodyTemplate('Choices={{input.5}}', 'text/plain', $schema);
    [, , , $plainText] = $client->prepare($target, $capture, $step, [], inputValues: $values);
    if ($plainText !== 'Choices=["0","review"]') {
        throw new RuntimeException('Plain-text action inputs did not serialize multiple options.');
    }
    $step['config']['content_type'] = 'multipart/form-data';
    $step['config']['body_template'] = $client::parseBodyTemplate('{"choices":"{{input.5}}"}', 'multipart/form-data', $schema);
    [, , , $multipart] = $client->prepare($target, $capture, $step, [], inputValues: $values);
    if ($multipart !== ['choices' => '["0","review"]']) {
        throw new RuntimeException('Multipart action inputs did not serialize multiple options.');
    }
    foreach ([
        static fn () => $client::parseBodyTemplate('{"missing":"{{input.3}}"}', 'application/json', $schema),
        static fn () => Catch\Support\ActionInputs::values($schema, array_replace($values, [5 => ['invalid']])),
        static fn () => Catch\Support\ActionInputs::values($schema, array_replace($values, [2 => INF])),
    ] as $invalid) {
        try {
            $invalid();
        } catch (InvalidArgumentException) {
            continue;
        }
        throw new RuntimeException('Invalid custom action input was accepted.');
    }
});

$test('Swagger UI is fully local', function () use ($root) {
    $index = (string)file_get_contents($root . '/public/docs/api/index.html');
    foreach (['swagger-ui.css','swagger-ui-bundle.js','swagger-ui-standalone-preset.js','LICENSE'] as $asset) {
        if (!is_file($root . '/public/vendor/swagger-ui/' . $asset)) {
            throw new RuntimeException('Missing Swagger UI vendor asset: ' . $asset);
        }
    }if (!str_contains($index, '/vendor/swagger-ui/') || preg_match('/(?:src|href)=["\']https?:/i', $index)) {
        throw new RuntimeException('Swagger UI has an external runtime dependency');
    }
});

$test('Installed app badge mirrors the known inbox count', function () use ($root) {
    $badge = (string) file_get_contents($root . '/public/assets/js/app-badge.js');
    $app = (string) file_get_contents($root . '/public/assets/js/app.js');
    $layout = (string) file_get_contents($root . '/app/Views/layout.html');
    $worker = (string) file_get_contents($root . '/public/service-worker.js');

    foreach (['setAppBadge', 'clearAppBadge', 'capture:collection-changed', 'data-collection-status="inbox"', 'Notification.requestPermission', 'catch-inbox-count'] as $required) {
        if (!str_contains($badge, $required)) {
            throw new RuntimeException('App badge integration is incomplete: ' . $required);
        }
    }
    if (!str_contains($app, 'initAppBadge') || !str_contains($layout, 'data-authenticated=')) {
        throw new RuntimeException('App badge initialization is missing.');
    }
    if (!str_contains((string) file_get_contents($root . '/app/Views/account/settings.html'), 'data-enable-app-badge')) {
        throw new RuntimeException('App badge permission control is missing.');
    }
    if (!str_contains($worker, '/assets/js/app-badge.js?v=3')) {
        throw new RuntimeException('App badge module is missing from the offline shell.');
    }
});
exit($failures ? 1 : 0);
