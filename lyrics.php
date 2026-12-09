<?php
/*
 * Lyrics of the current track for moOde: JSON responses for the index.html page.
 * Web:
 *   lyrics.php?action=status               MPD status and current track (frequent, lightweight call)
 *   lyrics.php?file=<relative path>        lyrics of the track; path relative to the MPD music folder,
 *                                          as MPD returns it (e.g. NAS/Music/Artist/Album/01.flac)
 *   lyrics.php?action=check&file=<...>     only whether the track has lyrics (for the link in the moOde interface, moode-hook.js):
 *                                          ok, error, hasLyrics, type (of the lyrics to show), audioFormat
 *   POST lyrics.php?action=seek            songId, positionMs: moves the current track to a position (click on a line);
 *                                          ok, error. Only with POST: it changes the player state
 * CLI (check of a file): php lyrics.php /absolute/path/track.flac
 * Responses: see MoodeLyrics_MpdClient::readPlayerStatus() and MoodeLyrics_Reader::readFile()
 */
require_once __DIR__.'/MoodeLyrics_Reader.inc.php';
require_once __DIR__.'/MoodeLyrics_MpdClient.inc.php';

$musicRootPath='/var/lib/mpd/music';	// MPD music folder on moOde
$getId3FilePath=__DIR__.'/getid3/getid3.php';
$mpdHost='localhost';	// or the path of the MPD unix socket
$mpdPort=6600;
$mpdPassword=NULL;

$jsonFlags=JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES;
if (defined('JSON_INVALID_UTF8_SUBSTITUTE')) $jsonFlags|=JSON_INVALID_UTF8_SUBSTITUTE;

if (PHP_SAPI==='cli') {
	$reader=new MoodeLyrics_Reader($getId3FilePath);
	$result=$reader->readFile(isset($argv[1]) ? $argv[1] : '');
	echo json_encode($result,$jsonFlags|JSON_PRETTY_PRINT),"\n";
	exit($result['ok'] ? 0 : 1);
}

$httpStatus=200;
$action=isset($_GET['action']) ? (string)$_GET['action'] : 'lyrics';
if ($action==='status') {
	$mpd=new MoodeLyrics_MpdClient($mpdHost,$mpdPort,$mpdPassword);
	$status=$mpd->connect() ? $mpd->readPlayerStatus() : NULL;
	if ($status===NULL) {
		$result=array('ok'=>FALSE,'error'=>$mpd->getLastError());
	} else {
		$result=array('ok'=>TRUE,'error'=>NULL)+$status;
		// TRUE if the track is a library file, hence with lyrics to read (not radio, streaming, UPnP)
		$result['hasFile']=($status['file']!==NULL && MoodeLyrics_Reader::resolveMusicFilePath($musicRootPath,$status['file'])!==NULL);
	}
	$mpd->close();
} elseif ($action==='seek') {
	$songId=isset($_POST['songId']) ? filter_var($_POST['songId'],FILTER_VALIDATE_INT,array('options'=>array('min_range'=>0))) : FALSE;
	$positionMs=isset($_POST['positionMs']) ? filter_var($_POST['positionMs'],FILTER_VALIDATE_INT,array('options'=>array('min_range'=>0))) : FALSE;
	if ($_SERVER['REQUEST_METHOD']!=='POST') {
		$httpStatus=405;
		header('Allow: POST');
		$result=array('ok'=>FALSE,'error'=>'POST only');
	} elseif ($songId===FALSE || $positionMs===FALSE) {
		$httpStatus=400;
		$result=array('ok'=>FALSE,'error'=>'Invalid songId or positionMs');
	} else {
		$mpd=new MoodeLyrics_MpdClient($mpdHost,$mpdPort,$mpdPassword);
		$done=$mpd->connect() && $mpd->seekCurrentSong($songId,$positionMs);
		$result=array('ok'=>$done,'error'=>$done ? NULL : $mpd->getLastError());
		$mpd->close();
	}
} elseif ($action==='lyrics' || $action==='check') {
	$relativePath=isset($_GET['file']) ? (string)$_GET['file'] : '';
	$filePath=MoodeLyrics_Reader::resolveMusicFilePath($musicRootPath,$relativePath);
	if ($filePath===NULL) {
		$httpStatus=400;
		$result=array('ok'=>FALSE,'error'=>'Invalid path');
	} else {
		$reader=new MoodeLyrics_Reader($getId3FilePath);
		$result=$reader->readFile($filePath);
		$result['file']=$relativePath;	// does not expose the absolute path
		if ($action==='check') {
			$result=array(
				'ok'=>$result['ok'],
				'error'=>$result['error'],
				'hasLyrics'=>($result['preferredIndex']!==NULL),
				'type'=>($result['preferredIndex']!==NULL ? $result['lyrics'][$result['preferredIndex']]['type'] : NULL),
				'audioFormat'=>$result['audioFormat'],
			);
		}
	}
} else {
	$httpStatus=400;
	$result=array('ok'=>FALSE,'error'=>'Invalid action');
}
http_response_code($httpStatus);
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
echo json_encode($result,$jsonFlags);
