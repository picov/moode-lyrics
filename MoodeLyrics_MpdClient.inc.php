<?php
/*
 * MoodeLyrics_MpdClient
 *
 * Minimal client of the MPD protocol (text lines over TCP, port 6600, or over a unix socket):
 * only the commands needed by the lyrics page (status, currentsong, and seekcur for a click on a line).
 */
class MoodeLyrics_MpdClient {

	protected
		$host,
		$port,
		$password,
		$timeoutSeconds=2,
		$socket=NULL,
		$lastError=NULL
	;

	/**
	 * @param string $host MPD host name or address, or absolute path of its unix socket (e.g. /run/mpd/socket)
	 * @param int $port ignored with the unix socket
	 * @param string|null $password MPD password, if configured
	 */
	function __construct($host='localhost',$port=6600,$password=NULL) {
		$this->host=$host;
		$this->port=(int)$port;
		$this->password=$password;
	}

	/**
	 * @return string|null description of the last error
	 */
	function getLastError() {
		return $this->lastError;
	}

	/**
	 * @return bool
	 */
	function connect() {
		$this->disconnect(TRUE);
		$this->lastError=NULL;
		$errorNumber=0;
		$errorString='';
		if (substr($this->host,0,1)==='/') $socket=@fsockopen('unix://'.$this->host,-1,$errorNumber,$errorString,$this->timeoutSeconds);
		else $socket=@fsockopen($this->host,$this->port,$errorNumber,$errorString,$this->timeoutSeconds);
		if ($socket===FALSE) {
			$this->lastError='Could not connect to MPD'.($errorString!=='' ? ' ('.$errorString.')' : '');
			return FALSE;
		}
		return $this->initializeConnection($socket);
	}

	/**
	 * Closes the connection (with MPD's "close" command).
	 */
	function close() {
		$this->disconnect(TRUE);
	}

	/**
	 * Sends a command and reads the response up to "OK".
	 * @param string $command
	 * @return array|null field=>value as sent by MPD (repeated fields, e.g. several Artist, joined with ", "), NULL on error
	 */
	function command($command) {
		if ($this->socket===NULL) {
			$this->lastError='Not connected to MPD';
			return NULL;
		}
		if (@fwrite($this->socket,$command."\n")===FALSE) {
			$this->lastError='Connection to MPD lost';
			$this->disconnect(FALSE);
			return NULL;
		}
		$data=array();
		while (($line=fgets($this->socket))!==FALSE) {
			$line=rtrim($line,"\r\n");
			if ($line==='OK') return $data;
			if (strncmp($line,'ACK ',4)===0) {
				$this->lastError='MPD error: '.substr($line,4);
				return NULL;
			}
			$separatorPosition=strpos($line,': ');
			if ($separatorPosition===FALSE) continue;
			$key=substr($line,0,$separatorPosition);
			$value=substr($line,$separatorPosition+2);
			$data[$key]=isset($data[$key]) ? $data[$key].', '.$value : $value;
		}
		$metaData=stream_get_meta_data($this->socket);
		$this->lastError=empty($metaData['timed_out']) ? 'Connection to MPD lost' : 'MPD is not responding';
		$this->disconnect(FALSE);
		return NULL;
	}

	/**
	 * Player status and current track.
	 * @return array|null NULL on error (see getLastError())
	 *  state       play | pause | stop
	 *  songId      id of the track in the MPD queue, NULL if there is no current track
	 *  elapsedMs   position in milliseconds
	 *  durationMs  duration in milliseconds, NULL if unknown (streams)
	 *  file        path relative to the MPD music folder (URL for streams), NULL if there is no current track
	 *  title, artist, album, name (stream station), audio (e.g. "96000:24:2"): NULL if missing
	 */
	function readPlayerStatus() {
		$status=$this->command('status');
		if ($status===NULL) return NULL;
		$song=array();
		if (isset($status['songid'])) {
			$song=$this->command('currentsong');
			if ($song===NULL) return NULL;
		}
		$elapsedSeconds=0;
		if (isset($status['elapsed'])) $elapsedSeconds=(float)$status['elapsed'];
		elseif (isset($status['time'])) {
			// old MPD versions: "elapsed seconds:total seconds"
			$timeParts=explode(':',$status['time']);
			$elapsedSeconds=(float)$timeParts[0];
		}
		$durationSeconds=NULL;
		if (isset($status['duration'])) $durationSeconds=(float)$status['duration'];
		elseif (isset($song['duration'])) $durationSeconds=(float)$song['duration'];
		elseif (isset($song['Time'])) $durationSeconds=(float)$song['Time'];
		return array(
			'state'=>isset($status['state']) ? $status['state'] : 'stop',
			'songId'=>isset($status['songid']) ? (int)$status['songid'] : NULL,
			'elapsedMs'=>(int)round($elapsedSeconds*1000),
			'durationMs'=>($durationSeconds!==NULL && $durationSeconds>0) ? (int)round($durationSeconds*1000) : NULL,
			'file'=>$this->fieldValue($song,'file'),
			'title'=>$this->fieldValue($song,'Title'),
			'artist'=>$this->fieldValue($song,'Artist'),
			'album'=>$this->fieldValue($song,'Album'),
			'name'=>$this->fieldValue($song,'Name'),
			'audio'=>$this->fieldValue($status,'audio'),
		);
	}

	/**
	 * Moves the current track to a position (click on a line of the lyrics page), only if it is still the track the page shows:
	 * by the time the click arrives the track may have changed. The player state does not change (paused stays paused).
	 * @param int $songId id of the track in the MPD queue, as returned by readPlayerStatus()
	 * @param int $positionMs
	 * @return bool FALSE on error (see getLastError())
	 */
	function seekCurrentSong($songId,$positionMs) {
		$status=$this->command('status');
		if ($status===NULL) return FALSE;
		if (!isset($status['songid']) || (int)$status['songid']!==(int)$songId) {
			$this->lastError='The track has changed';
			return FALSE;
		}
		if (!isset($status['state']) || $status['state']==='stop') {
			$this->lastError='The player is stopped';
			return FALSE;
		}
		// %F: decimal point whatever the locale
		return $this->command('seekcur '.sprintf('%.3F',max(0,(int)$positionMs)/1000))!==NULL;
	}

	protected function initializeConnection($socket) {
		stream_set_timeout($socket,$this->timeoutSeconds);
		$this->socket=$socket;
		$greeting=fgets($socket);
		if ($greeting===FALSE || strncmp($greeting,'OK MPD ',7)!==0) {
			$this->lastError=($greeting===FALSE) ? 'MPD is not responding' : 'Unexpected reply from MPD';
			$this->disconnect(FALSE);
			return FALSE;
		}
		if ($this->password!==NULL && $this->password!=='') {
			if ($this->command('password '.$this->quoteArgument($this->password))===NULL) {
				$this->disconnect(TRUE);
				return FALSE;
			}
		}
		return TRUE;
	}

	protected function disconnect($sendCloseCommand) {
		if ($this->socket===NULL) return;
		if ($sendCloseCommand) @fwrite($this->socket,"close\n");
		@fclose($this->socket);
		$this->socket=NULL;
	}

	protected function quoteArgument($value) {
		return '"'.addcslashes($value,'"\\').'"';
	}

	protected function fieldValue($data,$key) {
		return (isset($data[$key]) && $data[$key]!=='') ? $data[$key] : NULL;
	}
}
