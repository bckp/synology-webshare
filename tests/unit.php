<?php

define('USER_IS_FREE', 1);
define('USER_IS_PREMIUM', 2);
define('LOGIN_FAIL', 0);

define('DOWNLOAD_URL', 'download_url');
define('DOWNLOAD_ERROR', 'download_error');

define('ERR_NOT_SUPPORT_TYPE', 'err_not_support_type');
define('ERR_FILE_NO_EXIST', 'err_file_no_exists');

define('DOWNLOAD_STATION_USER_AGENT', 'synology');

require dirname(__DIR__) . '/webshare.php';

class TestWebshareClient extends SynoFileHostingWebshare
{
	public $requests = [];
	private $responses;

	public function __construct($url, $username, $password, array $responses)
	{
		parent::__construct($url, $username, $password);
		$this->responses = $responses;
	}

	protected function request($url, array $headers = [], array $data = [])
	{
		preg_match('~/api/(?P<action>[^/]+)/$~', $url, $matches);
		$action = $matches['action'];
		$this->requests[] = ['action' => $action, 'data' => $data];

		if (empty($this->responses[$action])) {
			return false;
		}
		return array_shift($this->responses[$action]);
	}
}

function response($status, array $values = [])
{
	$xml = '<response><status>' . $status . '</status>';
	foreach ($values as $key => $value) {
		$xml .= '<' . $key . '>' . htmlspecialchars($value, ENT_XML1) . '</' . $key . '>';
	}
	return $xml . '</response>';
}

function assertSameValue($expected, $actual, $description)
{
	if ($expected !== $actual) {
		throw new Exception($description . "\nExpected: " . var_export($expected, true) . "\nActual: " . var_export($actual, true));
	}
}

$publicLink = 'https://free.19.dl.wsfiles.cz/1/abc/1/token/file.mkv';
$vipLink = 'https://vip.19.dl.wsfiles.cz/1/abc/1/token/file.mkv';
$shareUrl = 'https://webshare.cz/#/file/Abc123/';

$tests = [
	'direct wsfiles URL is returned unchanged' => function () use ($publicLink) {
		$client = new TestWebshareClient($publicLink, '', '', []);
		assertSameValue([DOWNLOAD_URL => $publicLink], $client->GetDownloadInfo(), 'Direct URL result');
		assertSameValue([], $client->requests, 'Direct URL must not call the API');
	},
	'direct URL whitespace is removed' => function () use ($publicLink) {
		$client = new TestWebshareClient(" \t{$publicLink}\n", '', '', []);
		assertSameValue([DOWNLOAD_URL => $publicLink], $client->GetDownloadInfo(), 'Trimmed direct URL result');
		assertSameValue([], $client->requests, 'Direct URL must not call the API');
	},
	'insecure direct URL is rejected' => function () use ($publicLink) {
		$client = new TestWebshareClient(str_replace('https://', 'http://', $publicLink), '', '', []);
		assertSameValue([DOWNLOAD_ERROR => ERR_NOT_SUPPORT_TYPE], $client->GetDownloadInfo(), 'HTTP direct URL result');
		assertSameValue([], $client->requests, 'Rejected direct URL must not call the API');
	},
	'public Webshare link returns a forced HTTPS download URL' => function () use ($shareUrl, $publicLink) {
		$client = new TestWebshareClient($shareUrl, '', '', [
			'file_link' => [response('OK', ['link' => $publicLink])],
		]);
		assertSameValue([DOWNLOAD_URL => $publicLink], $client->GetDownloadInfo(), 'Public file result');
		assertSameValue(['file_link'], array_column($client->requests, 'action'), 'Anonymous request sequence');
		assertSameValue('file_download', $client->requests[0]['data']['download_type'], 'Download type');
		assertSameValue(1, $client->requests[0]['data']['force_https'], 'HTTPS flag');
		assertSameValue(false, isset($client->requests[0]['data']['wst']), 'Anonymous request must not send a token');
	},
	'unsupported URL reports the Download Station error' => function () {
		$client = new TestWebshareClient('https://example.com/file/Abc123', '', '', []);
		assertSameValue([DOWNLOAD_ERROR => ERR_NOT_SUPPORT_TYPE], $client->GetDownloadInfo(), 'Unsupported URL result');
	},
	'temporarily unavailable public file reports file unavailable' => function () use ($shareUrl) {
		$client = new TestWebshareClient($shareUrl, '', '', [
			'file_link' => [response('FATAL', ['code' => 'FILE_LINK_FATAL_4'])],
		]);
		assertSameValue([DOWNLOAD_ERROR => ERR_FILE_NO_EXIST], $client->GetDownloadInfo(), 'Unavailable file result');
	},
	'configured account authenticates before requesting a file link' => function () use ($shareUrl, $vipLink) {
		$client = new TestWebshareClient($shareUrl, 'test@example.com', 'secret', [
			'salt' => [response('OK', ['salt' => 'testsalt'])],
			'login' => [response('OK', ['token' => 'test-token'])],
			'file_link' => [response('OK', ['link' => $vipLink])],
		]);
		assertSameValue([DOWNLOAD_URL => $vipLink], $client->GetDownloadInfo(), 'Authenticated download result');
		assertSameValue(['salt', 'login', 'file_link'], array_column($client->requests, 'action'), 'Authenticated request sequence');
		assertSameValue('test-token', $client->requests[2]['data']['wst'], 'Authenticated request token');
		assertSameValue('file_download', $client->requests[2]['data']['download_type'], 'Authenticated download type');
		assertSameValue(1, $client->requests[2]['data']['force_https'], 'Authenticated HTTPS flag');
	},
	'configured account login failure does not fall back to an anonymous download' => function () use ($shareUrl, $publicLink) {
		$client = new TestWebshareClient($shareUrl, 'test@example.com', 'wrong-secret', [
			'salt' => [response('OK', ['salt' => 'testsalt'])],
			'login' => [response('FATAL', ['code' => 'LOGIN_FATAL_1'])],
			'file_link' => [response('OK', ['link' => $publicLink])],
		]);
		assertSameValue([DOWNLOAD_ERROR => LOGIN_FAIL], $client->GetDownloadInfo(), 'Failed login must fail download');
		assertSameValue(['salt', 'login'], array_column($client->requests, 'action'), 'Failed login must not call file_link');
	},
	'configured account retries after transient authentication failures' => function () use ($shareUrl, $vipLink) {
		$client = new TestWebshareClient($shareUrl, 'test@example.com', 'secret', [
			'salt' => [false, response('OK', ['salt' => 'testsalt'])],
			'login' => [false, response('OK', ['token' => 'test-token'])],
			'file_link' => [response('OK', ['link' => $vipLink])],
		]);

		assertSameValue([DOWNLOAD_ERROR => LOGIN_FAIL], $client->GetDownloadInfo(), 'Transient salt failure');
		assertSameValue([DOWNLOAD_ERROR => LOGIN_FAIL], $client->GetDownloadInfo(), 'Transient login failure');
		assertSameValue([DOWNLOAD_URL => $vipLink], $client->GetDownloadInfo(), 'Download succeeds after authentication recovers');
		assertSameValue(['salt', 'salt', 'login', 'login', 'file_link'], array_column($client->requests, 'action'), 'Failed requests are retried and successful salt is reused');
		assertSameValue('test-token', $client->requests[4]['data']['wst'], 'Recovered authentication token');
	},
	'configured account unavailable file does not retry anonymously' => function () use ($shareUrl, $publicLink) {
		$client = new TestWebshareClient($shareUrl, 'test@example.com', 'secret', [
			'salt' => [response('OK', ['salt' => 'testsalt'])],
			'login' => [response('OK', ['token' => 'test-token'])],
			'file_link' => [
				response('FATAL', ['code' => 'FILE_LINK_FATAL_1']),
				response('OK', ['link' => $publicLink]),
			],
		]);
		assertSameValue([DOWNLOAD_ERROR => ERR_FILE_NO_EXIST], $client->GetDownloadInfo(), 'Unavailable authenticated file result');
		assertSameValue(['salt', 'login', 'file_link'], array_column($client->requests, 'action'), 'Authenticated failure must not retry anonymously');
		assertSameValue('test-token', $client->requests[2]['data']['wst'], 'Authenticated file_link token');
	},
	'verify without credentials fails without calling the API' => function () use ($shareUrl) {
		$client = new TestWebshareClient($shareUrl, '', '', []);
		assertSameValue(LOGIN_FAIL, $client->Verify(), 'Missing credentials verification');
		assertSameValue([], $client->requests, 'Missing credentials must not call the API');
	},
	'verify followed by download reuses the session token' => function () use ($shareUrl, $vipLink) {
		$client = new TestWebshareClient($shareUrl, 'test@example.com', 'secret', [
			'salt' => [response('OK', ['salt' => 'testsalt'])],
			'login' => [response('OK', ['token' => 'test-token'])],
			'user_data' => [response('OK', ['vip' => '1'])],
			'file_link' => [response('OK', ['link' => $vipLink])],
		]);
		assertSameValue(USER_IS_PREMIUM, $client->Verify(), 'Premium account verification');
		assertSameValue([DOWNLOAD_URL => $vipLink], $client->GetDownloadInfo(), 'Authenticated download after verify');
		assertSameValue(['salt', 'login', 'user_data', 'file_link'], array_column($client->requests, 'action'), 'Session token reuse sequence');
		assertSameValue('test-token', $client->requests[3]['data']['wst'], 'Reused session token');
	},
	'free account verification succeeds' => function () use ($shareUrl) {
		$client = new TestWebshareClient($shareUrl, 'test@example.com', 'secret', [
			'salt' => [response('OK', ['salt' => 'testsalt'])],
			'login' => [response('OK', ['token' => 'test-token'])],
			'user_data' => [response('OK', ['vip' => '0'])],
		]);
		assertSameValue(USER_IS_FREE, $client->Verify(), 'Free account verification');
	},
	'premium account verification accepts the Synology argument' => function () use ($shareUrl) {
		$client = new TestWebshareClient($shareUrl, 'test@example.com', 'secret', [
			'salt' => [response('OK', ['salt' => 'testsalt'])],
			'login' => [response('OK', ['token' => 'test-token'])],
			'user_data' => [response('OK', ['vip' => '1'])],
		]);
		assertSameValue(USER_IS_PREMIUM, $client->Verify(true), 'Premium account verification');
	},
	'user data API failure does not report a free account' => function () use ($shareUrl) {
		$client = new TestWebshareClient($shareUrl, 'test@example.com', 'secret', [
			'salt' => [response('OK', ['salt' => 'testsalt'])],
			'login' => [response('OK', ['token' => 'test-token'])],
			'user_data' => [response('FATAL', ['code' => 'USER_DATA_FATAL'])],
		]);
		assertSameValue(LOGIN_FAIL, $client->Verify(), 'Failed user data request');
	},
	'plugin identity and public signatures stay compatible' => function () use ($shareUrl) {
		$info = json_decode(file_get_contents(dirname(__DIR__) . '/INFO'), true);
		assertSameValue('Webshare.cz', $info['name'], 'Stable plugin name');

		$constructor = new ReflectionMethod('SynoFileHostingWebshare', '__construct');
		assertSameValue(4, $constructor->getNumberOfParameters(), 'Constructor parameter count');
		assertSameValue(3, $constructor->getNumberOfRequiredParameters(), 'Constructor required parameter count');

		$verify = new ReflectionMethod('SynoFileHostingWebshare', 'Verify');
		assertSameValue(1, $verify->getNumberOfParameters(), 'Verify parameter count');
		assertSameValue(0, $verify->getNumberOfRequiredParameters(), 'Verify required parameter count');

		$client = new SynoFileHostingWebshare($shareUrl, '', '', ['source' => 'test']);
		assertSameValue(true, $client instanceof SynoFileHostingWebshare, 'Constructor accepts HostInfo');
	},
];

$passed = 0;
foreach ($tests as $name => $test) {
	$test();
	$passed++;
	echo "PASS: {$name}" . PHP_EOL;
}

echo PHP_EOL . "{$passed} tests passed" . PHP_EOL;
