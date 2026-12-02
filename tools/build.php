<?php

/**
* Builds the website into the _site folder with the latest schedule.
*
* Run by .github/workflows/update-schedule.yml. Not part of the website.
*
* Any page can show the schedule: put these two lines where it should go,
* and the build fills in what's between them.
*
*     <!-- schedule:start -->
*     <!-- schedule:end -->
*
* If the doc can't be downloaded, nothing is published and the live site stays as
* it is until a later run succeeds. Nothing is ever copied back from the live site.
*
* The site is published whenever anything in it differs from what's live,
* checked by a fingerprint of every file, so no change can get stranded.
*/

require __DIR__ . '/gdoc_schedule.php';

$root = dirname(__DIR__);
$out = $root . '/_site';
$start = '<!-- schedule:start -->';
$end = '<!-- schedule:end -->';

// folders and files that are not part of the website
$skip = array('.git', '.github', 'tools', '_site', 'README.md', '.gitignore');

$live = rtrim((string) getenv('LIVE_URL'), '/');
$force = (getenv('FORCE_DEPLOY') === 'true');


// ------------------------------------------------- copy the site to _site

build_remove($out);
build_copy($root, $out, $skip);


// ------------------------------------------------- get the latest schedule

$fresh = false;
$id = build_doc_id((string) getenv('SCHEDULE_DOC'));

if ($id === false)
{
	build_warning('The schedule doc address is not set up: paste it into SCHEDULE_DOC in .github/workflows/update-schedule.yml.');
}
else
{
	$source = defined('SCHEDULE_EXPORT_URL') ? SCHEDULE_EXPORT_URL : 'https://docs.google.com/document/d/' . $id . '/export?format=';
	$fresh = gdoc_schedule_build($source);

	if ($fresh === false) build_warning('Could not get the schedule from Google, so nothing was published this time; the site stays as it is and the next run tries again. ' . gdoc_schedule_problem());
}


// ------------------------------------------------- put it into the pages

$changed = false;
$pages = 0;

foreach (build_html_files($out) as $file)
{
	$page = file_get_contents($file);
	$a = strpos($page, $start);
	$b = ($a === false) ? false : strpos($page, $end, $a);
	if ($b === false) continue;

	$pages++;
	$path = substr($file, strlen($out) + 1);
	// the schedule only ever comes from the doc itself, never from the live site
	// (a copy read back from the live site can be an old cached one)
	if ($fresh !== false)
	{
		$page = substr($page, 0, $a + strlen($start)) . "\n" . trim($fresh) . "\n" . substr($page, $b);
		file_put_contents($file, $page);
		echo $path . ": schedule put in from the doc\n";
	}
}

// give each page's own stylesheets a version stamp (schedule.css?v=1a2b3c4d),
// so a page always loads the stylesheet it was built with, never an older copy
foreach (build_html_files($out) as $file)
{
	$page = file_get_contents($file);
	$stamped = build_stamp_css($page, dirname($file));
	if ($stamped !== $page) file_put_contents($file, $stamped);
}

if ($pages == 0) build_warning('No page has the <!-- schedule:start --> and <!-- schedule:end --> lines, so the schedule is not shown anywhere.');


// ------------------------------------------------- publish only if anything differs from what's live

// A fingerprint of the whole built site (every file and its contents) is
// published with it. Each run compares the new fingerprint with the live one,
// so any change at all (the schedule, a page, the CSS, a picture) goes out,
// even if the run that should have published it was cancelled or failed.
$fingerprint = build_fingerprint($out);
file_put_contents($out . '/build-fingerprint.txt', $fingerprint . "\n");

$live_fingerprint = ($live != '') ? build_live_fingerprint($live . '/build-fingerprint.txt') : false;

if ($live_fingerprint === false)
{
	echo "Could not read what's live, so publishing to be safe.\n";
	$changed = true;
}
elseif ($live_fingerprint !== $fingerprint)
{
	echo "The built site differs from what's live.\n";
	$changed = true;
}

// a push (a change to the site's files) is always published
if ($force) $changed = true;

// without the doc there's no schedule to publish, so publish nothing at all
// (the live site stays exactly as it is, and the next run tries again)
if ($fresh === false) $changed = false;

echo ($changed ? 'Publishing the site.' : 'Nothing has changed: not publishing.') . "\n";

if (getenv('GITHUB_OUTPUT')) file_put_contents(getenv('GITHUB_OUTPUT'), 'changed=' . ($changed ? 'true' : 'false') . "\n", FILE_APPEND);

exit(0);


// ------------------------------------------------------------- helpers


function build_doc_id($doc)
{
	$doc = trim($doc);
	if (preg_match('~/d/([A-Za-z0-9_-]{20,})~', $doc, $m)) $doc = $m[1];

	return preg_match('/^[A-Za-z0-9_-]{20,}$/', $doc) ? $doc : false;
}


function build_warning($message)
{
	// shows as a yellow note on the run in the Actions tab
	echo '::warning::' . str_replace(array("\r", "\n"), ' ', $message) . "\n";
}


/**
* Adds ?v=<first 8 characters of the file's fingerprint> to links to the site's
* own .css files. Links to other sites are left alone.
*/
function build_stamp_css($page, $dir)
{
	return preg_replace_callback('~(<link\b[^>]*\bhref\s*=\s*)(["\'])([^"\'?#]+\.css)(?:\?[^"\']*)?\2~i', function ($m) use ($dir)
	{
		if (preg_match('~^(https?:)?//~i', $m[3])) return $m[0];

		$path = $dir . '/' . ltrim($m[3], '/');
		if (!is_file($path)) return $m[0];

		return $m[1] . $m[2] . $m[3] . '?v=' . substr(hash_file('sha256', $path), 0, 8) . $m[2];
	}, $page);
}


/**
* One fingerprint for every file in the built site, names and contents.
*/
function build_fingerprint($dir)
{
	$files = array();
	$items = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS));

	foreach ($items as $item)
	{
		if (!$item->isFile()) continue;

		$path = substr($item->getPathname(), strlen($dir) + 1);
		if ($path == 'build-fingerprint.txt') continue;

		$files[$path] = hash_file('sha256', $item->getPathname());
	}

	ksort($files);

	$list = '';
	foreach ($files as $path => $hash) $list .= $path . ' ' . $hash . "\n";

	return hash('sha256', $list);
}


/**
* The fingerprint of the site that's live now, or false if it can't be read.
*/
function build_live_fingerprint($url)
{
	$got = gdoc_schedule_curl($url . '?t=' . time(), '');
	if ($got['body'] === false || $got['code'] != 200) return false;

	$found = trim($got['body']);

	return preg_match('/^[0-9a-f]{64}$/', $found) ? $found : false;
}


function build_same($x, $y)
{
	return preg_replace('/\s+/', ' ', trim($x)) === preg_replace('/\s+/', ' ', trim($y));
}


function build_copy($from, $to, $skip)
{
	@mkdir($to, 0755, true);

	foreach (scandir($from) as $name)
	{
		if ($name == '.' || $name == '..' || in_array($name, $skip)) continue;

		$a = $from . '/' . $name;
		$b = $to . '/' . $name;

		if (is_dir($a)) build_copy($a, $b, array());
		else copy($a, $b);
	}
}


function build_remove($path)
{
	if (!file_exists($path)) return;

	if (is_dir($path) && !is_link($path))
	{
		foreach (scandir($path) as $name)
		{
			if ($name != '.' && $name != '..') build_remove($path . '/' . $name);
		}

		rmdir($path);
	}
	else
	{
		unlink($path);
	}
}


function build_html_files($dir)
{
	$found = array();
	$items = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS));

	foreach ($items as $item)
	{
		if ($item->isFile() && preg_match('/\.html?$/i', $item->getFilename())) $found[] = $item->getPathname();
	}

	sort($found);

	return $found;
}
