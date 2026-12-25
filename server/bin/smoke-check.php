<?php
/**
 * Offline smoke check of the code paths that depend on third-party libraries.
 * Meant to be run after a PHP or composer upgrade : `composer check:smoke`.
 *
 * No network, database or real credential is needed : secrets are stubbed, PDO is
 * in-memory SQLite and Google clients get a throw-away service account generated
 * at run time.
 */
declare(strict_types=1);

use DI\ContainerBuilder;
use Lcobucci\JWT\Configuration;
use RedCrossQuest\Service\ClientInputValidator;
use RedCrossQuest\Service\RedCallService;
use RedCrossQuest\Service\SecretManagerService;
use Slim\Factory\AppFactory;
use Slim\Psr7\Factory\ServerRequestFactory;

$root = dirname(__DIR__);
require $root . '/vendor/autoload.php';

error_reporting(E_ALL);
$deprecations = [];
set_error_handler(function (int $level, string $message, string $file, int $line) use (&$deprecations): bool {
  if ($level & (E_DEPRECATED | E_USER_DEPRECATED)) {
    $deprecations["$message ($file:$line)"] = true;
    return true;
  }
  if (!(error_reporting() & $level)) {
    return true;
  }
  throw new ErrorException($message, 0, $level, $file, $line);
});

$failures = 0;
$check = function (string $name, callable $test) use (&$failures): void {
  try {
    $test();
    echo "ok   $name\n";
  } catch (Throwable $e) {
    $failures++;
    echo "FAIL $name : " . get_class($e) . ' : ' . substr($e->getMessage(), 0, 300) . "\n";
  }
};
$expect = function (bool $condition, string $message): void {
  if (!$condition) {
    throw new RuntimeException($message);
  }
};
$expectRejected = function (callable $call): void {
  try {
    $call();
  } catch (InvalidArgumentException) {
    return;
  }
  throw new RuntimeException('invalid input was accepted');
};

/* ---------- Throw-away Google credentials ---------- */
$privateKey = '';
openssl_pkey_export(openssl_pkey_new(['private_key_bits' => 2048]), $privateKey);
$credentials = tempnam(sys_get_temp_dir(), 'sa');
file_put_contents($credentials, json_encode([
  'type'         => 'service_account',
  'project_id'   => 'rcq-smoke',
  'private_key'  => $privateKey,
  'client_email' => 'smoke@rcq-smoke.iam.gserviceaccount.com',
  'client_id'    => '1',
  'token_uri'    => 'https://oauth2.googleapis.com/token',
]));
register_shutdown_function(static fn () => @unlink($credentials));
putenv("GOOGLE_APPLICATION_CREDENTIALS=$credentials");
putenv('GOOGLE_CLOUD_PROJECT=rcq-smoke');

/* ---------- Container, wired like public/rest/index.php ---------- */
$settings = [
  'online'      => false,
  'logger'      => ['name' => 'RCQ', 'level' => 'info'],
  'db'          => ['dsn' => 'sqlite::memory:', 'user' => ''],
  'PubSub'      => ['tronc_queteur_topic' => 't', 'tronc_queteur_update_topic' => 'u', 'queteur_approval_topic' => 'a'],
  'jwt'         => ['issuer' => 'https://rcq.local', 'audience' => 'https://rcq.local'],
  'ReCaptcha'   => ['lowestAcceptableScore' => 0.7],
  'RedCall'     => ['base_uri' => 'http://127.0.0.1:1/', 'timeout' => '2', 'token' => 'x', 'hashing_algorithm' => 'sha256'],
  'queteDates'  => [],
  'appSettings' => [
    'sessionLength' => 6, 'appUrl' => 'http://localhost:3000/', 'deploymentType' => 'D',
    'country' => 'fr', 'exportDataBucket' => 'rcq-_country_-_env_-export',
    'email' => ['sendgrid.sender' => 'smoke@example.org', 'thanksMailBatchSize' => 10],
  ],
];

$builder = new ContainerBuilder();
$builder->useAttributes(true);
$builder->addDefinitions(['settings' => $settings]);
(require $root . '/src/dependencies.php')($builder);
$builder->addDefinitions([
  SecretManagerService::class => fn () => new class extends SecretManagerService {
    public function __construct() {}
    public function getSecret(string $secretName): string
    {
      return 'smoke-secret-0123456789-0123456789-0123456789';
    }
  },
  PDO::class => fn () => new PDO('sqlite::memory:'),
]);
$container = $builder->build();
$logger = $container->get(Psr\Log\LoggerInterface::class);

/* ---------- Checks ---------- */
$check('every class in src/ loads', function () use ($root, $expect): void {
  $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator("$root/src", FilesystemIterator::SKIP_DOTS));
  foreach ($files as $file) {
    if ($file->getExtension() !== 'php' || !preg_match('/^\s*(abstract\s+|final\s+)?class\s+(\w+)/m', file_get_contents($file->getPathname()), $match)) {
      continue;
    }
    preg_match('/^namespace\s+([\w\\\\]+)/m', file_get_contents($file->getPathname()), $namespace);
    $class = ($namespace[1] ?? '') . '\\' . $match[2];
    $expect(class_exists($class), "cannot autoload $class");
  }
});

$check('every container entry can be built', function () use ($container): void {
  foreach ($container->getKnownEntryNames() as $entry) {
    $container->get($entry);
  }
});

$validator = new ClientInputValidator($logger);
$check('string validation', function () use ($validator, $expect, $expectRejected): void {
  $input = ['s' => ' abc ', 'long' => 'abcdef', 'mail' => 'a.b@croix-rouge.fr', 'bad' => 'nope',
            'uuid' => '0b6a1a4e-6f0e-4b8a-9d2e-3c5f7a9b1d2e', 'empty' => ''];
  $expect($validator->validateString('s', $input, 10, true) === 'abc', 'trim');
  $expect($validator->validateString('mail', $input, 50, true, ClientInputValidator::$EMAIL_VALIDATION) === 'a.b@croix-rouge.fr', 'email');
  $expect($validator->validateString('uuid', $input, 36, true, ClientInputValidator::$UUID_VALIDATION) === $input['uuid'], 'uuid');
  $expectRejected(fn () => $validator->validateString('long', $input, 3, true));
  $expectRejected(fn () => $validator->validateString('empty', $input, 3, true));
  $expectRejected(fn () => $validator->validateString('bad', $input, 50, true, ClientInputValidator::$EMAIL_VALIDATION));
  $expectRejected(fn () => $validator->validateString('bad', $input, 50, true, ClientInputValidator::$UUID_VALIDATION));
});

$check('integer validation', function () use ($validator, $expect, $expectRejected): void {
  $input = ['n' => '42', 'zero' => '0', 'neg' => '-1', 'big' => '101', 'text' => 'abc'];
  $expect($validator->validateInteger('n', $input, 100) === 42, 'int');
  $expect($validator->validateInteger('zero', $input, 100) === 0, 'zero');
  $expect($validator->validateInteger('n', $input) === 42, 'no max');
  foreach (['neg', 'big', 'text', 'missing'] as $key) {
    $expectRejected(fn () => $validator->validateInteger($key, $input, 100));
  }
});

$check('boolean validation', function () use ($validator, $expect, $expectRejected): void {
  $input = ['yes' => '1', 'no' => false, 'other' => 'maybe'];
  $expect($validator->validateBoolean('yes', $input, true) === true, 'true');
  $expect($validator->validateBoolean('no', $input, true) === false, 'false');
  $expectRejected(fn () => $validator->validateBoolean('other', $input, true));
});

$check('JWT issue, parse and validate', function () use ($container, $expect): void {
  $jwt   = $container->get(Configuration::class);
  $now   = new DateTimeImmutable();
  $token = $jwt->builder()
    ->issuedBy('https://rcq.local')->permittedFor('https://rcq.local')
    ->issuedAt($now)->expiresAt($now->modify('+1 hour'))
    ->getToken($jwt->signer(), $jwt->signingKey())->toString();
  $expect($jwt->validator()->validate($jwt->parser()->parse($token), ...$jwt->validationConstraints()), 'token rejected');
});

$check('HTTP request without token is rejected with 401', function () use ($container, $root, $expect): void {
  AppFactory::setContainer($container);
  $app = AppFactory::create();
  (require $root . '/src/middleware.php')($app);
  (require $root . '/src/routes.php')($app);
  $app->addRoutingMiddleware();
  $app->addBodyParsingMiddleware();
  $app->setBasePath('/rest');
  $request  = (new ServerRequestFactory())->createServerRequest('GET', '/rest/4/ul/1/queteurs');
  $response = $app->handle($request);
  $expect($response->getStatusCode() === 401, 'got HTTP ' . $response->getStatusCode());
});

$check('RedCall HTTP client accepts its options', function () use ($container): void {
  try {
    $container->get(RedCallService::class)->get('ping');
  } catch (GuzzleHttp\Exception\GuzzleException) {
    return; // nothing listens on port 1 : the request was built and sent
  }
  throw new RuntimeException('expected a connection error');
});

$check('Firebase rejects a malformed ID token', function () use ($container): void {
  try {
    $container->get(Kreait\Firebase\Auth::class)->verifyIdToken('not-a-token');
  } catch (Kreait\Firebase\Exception\Auth\FailedToVerifyToken) {
    return;
  }
  throw new RuntimeException('token was not rejected');
});

$check('reCAPTCHA rejects a fake token', function () use ($container, $expect): void {
  $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
  $_SERVER['HTTP_HOST']   = 'localhost';
  $result = $container->get(RedCrossQuest\Service\ReCaptchaService::class)->verify('fake', 'login', 'smoke');
  $expect($result === 4, "verify() returned $result");
});

$check('Slack message is serialized and sent', function () use ($expect): void {
  $http = new class implements Psr\Http\Client\ClientInterface {
    public string $sent = '';
    public function sendRequest(Psr\Http\Message\RequestInterface $request): Psr\Http\Message\ResponseInterface
    {
      $this->sent = (string) $request->getBody();
      return new Nyholm\Psr7\Response(200, ['Content-Type' => 'application/json'], '{"ok":true,"channel":"C1","ts":"1.0","message":{"type":"message","text":"smoke"}}');
    }
  };
  JoliCode\Slack\ClientFactory::create('xoxb-smoke', $http)->chatPostMessage(['channel' => 'monitoring-dev', 'text' => 'smoke']);
  $expect(str_contains($http->sent, 'monitoring-dev'), 'request body not sent');
});

foreach (array_keys($deprecations) as $deprecation) {
  echo "deprecated: " . substr($deprecation, 0, 250) . "\n";
}
echo $failures === 0 ? "OK\n" : "$failures check(s) FAILED\n";
exit($failures === 0 ? 0 : 1);
