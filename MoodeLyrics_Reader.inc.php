<?php
/*
 * MoodeLyrics_Reader
 *
 * Extracts song lyrics from an audio file:
 *  - from the embedded tags, read with getID3
 *    (FLAC/OGG: Vorbis comments LYRICS, UNSYNCEDLYRICS, SYNCEDLYRICS, LYRICS:<language>, ...;
 *    other formats go through getID3's normalized tags but have not been tested)
 *  - from a .lrc file with the same name as the track, in the same folder, if any
 *
 * For each lyrics found it detects the type:
 *  - plain         plain text, no timestamps
 *  - lrc           LRC synchronized by line:             [mm:ss.xx]Line text
 *  - lrc_enhanced  LRC with timestamps for words too:    [mm:ss.xx]<mm:ss.xx>Word <mm:ss.xx>word
 * and discards tags that do not contain real lyrics (see isJunkLyrics()).
 * Voice markers at the start of the lines ("v1:", "v2:", ...) are removed from the text (see voiceMarkerRegExp()).
 *
 * Independent of moOde: it receives the absolute path of the file.
 */
class MoodeLyrics_Reader {

	const
		TYPE_PLAIN='plain',
		TYPE_LRC='lrc',
		TYPE_LRC_ENHANCED='lrc_enhanced',
		SOURCE_LRC_FILE='lrcfile'
	;

	protected
		$getId3FilePath,
		$readSidecarLrcFile=TRUE,	// also looks for <track name>.lrc in the track folder
		$sidecarLrcFileMaxSize=1048576,
		$minTimedLinesRatio=0.5,	// minimum share of timed lines to consider the text an LRC
		$discardJunkLyrics=TRUE	// discards "lyrics" that are not lyrics (see isJunkLyrics())
	;

	/**
	 * @param string $getId3FilePath path of getid3/getid3.php
	 */
	function __construct($getId3FilePath) {
		$this->getId3FilePath=$getId3FilePath;
	}

	/**
	 * Reads the lyrics of the given audio file.
	 * @param string $filePath absolute path of the audio file
	 * @return array
	 *  ok             TRUE if the file was analyzed (even if it contains no lyrics)
	 *  error          error message or NULL
	 *  warnings       non-blocking errors reported by getID3
	 *  file           file path
	 *  format         file format detected by getID3 (flac, ogg, mp3, mp4, ...)
	 *  audioFormat    short name of the audio format to show (FLAC, MP3, ALAC, AAC, ...), NULL if unknown (see audioFormatLabel())
	 *  lyrics         list of the lyrics found (see buildLyricsEntry())
	 *  preferredIndex index in lyrics of the lyrics to show (the "richest": lrc_enhanced > lrc > plain), NULL if there are no lyrics
	 */
	function readFile($filePath) {
		$result=array(
			'ok'=>FALSE,
			'error'=>NULL,
			'warnings'=>array(),
			'file'=>$filePath,
			'format'=>NULL,
			'audioFormat'=>NULL,
			'lyrics'=>array(),
			'preferredIndex'=>NULL,
		);
		if (!is_string($filePath) || $filePath==='' || !is_file($filePath) || !is_readable($filePath)) {
			$result['error']='File not found or not readable';
			return $result;
		}
		if (!$this->loadGetId3()) {
			$result['error']='getID3 library not found';
			return $result;
		}

		// lyrics in the embedded tags
		$info=$this->analyzeFile($filePath);
		if (isset($info['fileformat'])) $result['format']=$info['fileformat'];
		if (!empty($info['error'])) $result['warnings']=array_values((array)$info['error']);
		if ($result['format']===NULL) {
			$result['error']='Unrecognized audio format';
			return $result;
		}
		$result['audioFormat']=$this->audioFormatLabel($info);
		if (!empty($info['tags']) && is_array($info['tags'])) {
			// $info['tags'][<tag format>][<lowercase key>] = array(values)
			foreach ($info['tags'] as $tagFormat=>$tagsData) {
				foreach ($tagsData as $key=>$values) {
					if (!$this->isLyricsKey($key)) continue;
					foreach ((array)$values as $value) {
						$this->appendLyrics($result['lyrics'],$tagFormat,$key,$value);
					}
				}
			}
		}

		// sidecar .lrc file
		if ($this->readSidecarLrcFile) {
			$lrcFilePath=$this->findSidecarLrcFile($filePath);
			if ($lrcFilePath!==NULL) $this->appendLyrics($result['lyrics'],self::SOURCE_LRC_FILE,basename($lrcFilePath),file_get_contents($lrcFilePath));
		}

		$result['preferredIndex']=$this->preferredLyricsIndex($result['lyrics']);
		$result['ok']=TRUE;
		return $result;
	}

	/**
	 * Builds the absolute path of a track from the path relative to the MPD music folder
	 * (MPD's "file" field, e.g. "NAS/Music/Artist/Album/01.flac").
	 * Rejects streams (radio, UPnP, ...), absolute paths and ".." segments.
	 * Symbolic links inside the music folder (NAS, USB, SDCARD) are the ones configured by moOde and remain valid.
	 * @param string $musicRootPath
	 * @param string $relativePath
	 * @return string|null NULL if the path is not acceptable
	 */
	static function resolveMusicFilePath($musicRootPath,$relativePath) {
		if (!is_string($relativePath) || $relativePath==='' || strpos($relativePath,"\0")!==FALSE) return NULL;
		$relativePath=str_replace('\\','/',$relativePath);
		if ($relativePath[0]==='/') return NULL;
		if (preg_match('#^[a-z][a-z0-9+.\-]*://#i',$relativePath)) return NULL;	// stream, not a file
		foreach (explode('/',$relativePath) as $segment) {
			if ($segment==='..') return NULL;
		}
		return rtrim($musicRootPath,'/').'/'.$relativePath;
	}

	protected function loadGetId3() {
		if (class_exists('getID3',FALSE)) return TRUE;
		if (!is_file($this->getId3FilePath)) return FALSE;
		require_once $this->getId3FilePath;
		return class_exists('getID3',FALSE);
	}

	protected function analyzeFile($filePath) {
		$getID3=new getID3();
		$getID3->setOption(array(
			'option_save_attachments'=>FALSE,	// does not load embedded cover art into memory
			'option_tags_html'=>FALSE,	// the HTML version of the tags is not needed
			'option_md5_data'=>FALSE,
			'option_sha1_data'=>FALSE,
		));
		return $getID3->analyze($filePath);
	}

	/**
	 * Short name of the audio format, as shown next to sample rate and bit depth: FLAC, MP3, ALAC, AAC, DSF, ...
	 * MP4/M4A files can contain ALAC (lossless) or AAC: told apart with getID3's "lossless" flag.
	 * @param array $info result of getID3::analyze()
	 * @return string|null
	 */
	protected function audioFormatLabel($info) {
		$fileFormat=isset($info['fileformat']) ? strtolower((string)$info['fileformat']) : '';
		$dataFormat=isset($info['audio']['dataformat']) ? strtolower(trim((string)$info['audio']['dataformat'])) : '';
		if ($fileFormat==='dsdiff') return 'DFF';	// for DSDIFF getID3 puts the compression type (DSD, DST) in dataformat
		if ($dataFormat==='mp4' || $dataFormat==='quicktime') return empty($info['audio']['lossless']) ? 'AAC' : 'ALAC';
		$labels=array(
			'vorbis'=>'OGG',
			'wavpack'=>'WV',
			'mac'=>'APE',	// Monkey's Audio
			'mpc'=>'MPC',
		);
		if (isset($labels[$dataFormat])) return $labels[$dataFormat];
		if ($dataFormat!=='') return strtoupper($dataFormat);
		return ($fileFormat!=='') ? strtoupper($fileFormat) : NULL;
	}

	/**
	 * Lyrics keys: lyrics, unsyncedlyrics, syncedlyrics, lyrics:eng, unsynchronised_lyric (ID3v2 USLT), ...
	 * lyricist (author of the lyrics) is excluded.
	 */
	protected function isLyricsKey($key) {
		$key=strtolower((string)$key);
		return strpos($key,'lyric')!==FALSE && strpos($key,'lyricist')===FALSE;
	}

	/**
	 * Language given as a suffix of the key (e.g. LYRICS:ENG, LYRICS-it).
	 * @return string|null
	 */
	protected function languageFromKey($key) {
		if (preg_match('/[:\-_ ]([a-z]{2,3})$/i',(string)$key,$matches)) return strtolower($matches[1]);
		return NULL;
	}

	protected function appendLyrics(&$lyricsList,$source,$key,$text) {
		if (!is_string($text)) return;
		$text=$this->normalizeText($text);
		if ($text==='') return;
		// same text already found in another tag (e.g. ID3 and Vorbis in the same file)
		foreach ($lyricsList as $lyrics) {
			if ($lyrics['text']===$text) return;
		}
		$entry=$this->buildLyricsEntry($source,$key,$text);
		if ($this->discardJunkLyrics && $this->isJunkLyrics($entry)) return;
		$lyricsList[]=$entry;
	}

	/**
	 * Lyrics tags that do not contain real lyrics (found in real files):
	 *  - LRC with only the header tags ([ti:] [ar:] [by:]) or only timestamps: the program that wrote the tags did not find the lyrics
	 *  - a single line with a link: signature of whoever distributed the file ("www.t.me/..."), advertising ("<a href=...>Find lyrics...</a>")
	 * Any other single line (e.g. "Instrumental") remains valid.
	 * @param array $entry see buildLyricsEntry()
	 * @return bool
	 */
	protected function isJunkLyrics($entry) {
		$textLines=array();
		foreach (explode("\n",$entry['plainText']) as $line) {
			$line=trim($line);
			if ($line==='' || preg_match($this->lrcIdTagRegExp(),$line)) continue;
			$textLines[]=$line;
		}
		if (empty($textLines)) return TRUE;
		if (count($textLines)===1 && preg_match('~^(?:(?:https?://|www\.)\S+|<a\s[^>]*>.*</a>)$~i',$textLines[0])) return TRUE;
		return FALSE;
	}

	/**
	 * @return array
	 *  source     tag format (vorbiscomment, id3v2, ...) or "lrcfile"
	 *  key        tag key (lowercase, as returned by getID3) or name of the .lrc file
	 *  language   language from the key suffix or from the LRC tag [la:], otherwise NULL
	 *  type       plain | lrc | lrc_enhanced
	 *  text       original text (normalized: UTF-8, \n line breaks)
	 *  plainText  text to show: without timestamps and without LRC header tags, in playback order
	 *  lines      LRC only: array(array(timeMs, text, words, voice)), sorted by time;
	 *             words is NULL or array(array(timeMs, text)) for lrc_enhanced;
	 *             voice is the voice marker of the line in lowercase ("v1", "v2", ...) or NULL
	 *  lrcTags    [ar:], [ti:], [al:], [by:], [offset:], ... tags of LRC lyrics and of plain lyrics that have them, otherwise NULL
	 */
	protected function buildLyricsEntry($source,$key,$text) {
		$entry=array(
			'source'=>$source,
			'key'=>$key,
			'language'=>($source===self::SOURCE_LRC_FILE ? NULL : $this->languageFromKey($key)),
			'type'=>self::TYPE_PLAIN,
			'text'=>$text,
			'plainText'=>$text,
			'lines'=>NULL,
			'lrcTags'=>NULL,
		);
		$lrc=$this->parseLrc($text);
		if ($lrc!==NULL) {
			$entry['type']=$lrc['type'];
			$entry['lines']=$lrc['lines'];
			$entry['lrcTags']=$lrc['tags'];
			$plainLines=array();
			foreach ($lrc['lines'] as $line) {
				$plainLines[]=$line['text'];
			}
			$entry['plainText']=trim(implode("\n",$plainLines));
		} else {
			// plain text with LRC header tags (e.g. SpotiFlac without synchronized lyrics: [ti:] [ar:] [by:] at the top):
			// left out of the text to show, kept in lrcTags
			$tags=array();
			$textLines=array();
			$voiceMarkersFound=FALSE;
			foreach (explode("\n",$text) as $line) {
				if (preg_match($this->lrcIdTagRegExp(),trim($line),$matches)) {
					$tags[strtolower($matches[1])]=trim($matches[2]);
					continue;
				}
				if (preg_match($this->voiceMarkerRegExp(),ltrim($line),$matches)) {
					$line=substr(ltrim($line),strlen($matches[0]));
					$voiceMarkersFound=TRUE;
				}
				$textLines[]=$line;
			}
			if (!empty($tags)) $entry['lrcTags']=$tags;
			if (!empty($tags) || $voiceMarkersFound) $entry['plainText']=trim(implode("\n",$textLines));
		}
		if ($entry['language']===NULL && $entry['lrcTags']!==NULL) {
			if (isset($entry['lrcTags']['la']) && $entry['lrcTags']['la']!=='') $entry['language']=strtolower($entry['lrcTags']['la']);
			elseif (isset($entry['lrcTags']['lang']) && $entry['lrcTags']['lang']!=='') $entry['language']=strtolower($entry['lrcTags']['lang']);
		}
		return $entry;
	}

	/**
	 * UTF-8 (old .lrc files can be Windows-1252 or UTF-16), \n line breaks, no BOM.
	 */
	protected function normalizeText($text) {
		if (strncmp($text,"\xFF\xFE",2)===0) $text=$this->convertToUtf8(substr($text,2),'UTF-16LE');
		elseif (strncmp($text,"\xFE\xFF",2)===0) $text=$this->convertToUtf8(substr($text,2),'UTF-16BE');
		elseif (strncmp($text,"\xEF\xBB\xBF",3)===0) $text=substr($text,3);
		if (!preg_match('//u',$text)) $text=$this->convertToUtf8($text,'Windows-1252');
		$text=str_replace(array("\r\n","\r"),"\n",$text);
		return trim($text);
	}

	protected function convertToUtf8($text,$fromEncoding) {
		if (function_exists('mb_convert_encoding')) return mb_convert_encoding($text,'UTF-8',$fromEncoding);
		if (function_exists('iconv')) {
			$converted=@iconv($fromEncoding,'UTF-8//IGNORE',$text);
			if ($converted!==FALSE) return $converted;
		}
		return '';
	}

	/**
	 * Detects and parses an LRC text.
	 * @return array|null NULL if the text is not an LRC, otherwise array(type, lines, tags)
	 */
	protected function parseLrc($text) {
		$timeTagRegExp='/^\[(\d{1,3}):(\d{1,2})(?:[.:](\d{1,3}))?\]/';
		$idTagRegExp=$this->lrcIdTagRegExp();
		$lines=array();
		$tags=array();
		$timedLinesCount=0;
		$untimedLinesCount=0;
		$hasWords=FALSE;
		$sequence=0;
		foreach (explode("\n",$text) as $line) {
			$line=trim($line);
			if ($line==='') continue;
			// one or more timestamps at the start of the line (more timestamps = repeated line, e.g. chorus)
			$timesMs=array();
			while (preg_match($timeTagRegExp,$line,$matches)) {
				$timesMs[]=$this->lrcTimeToMs($matches[1],$matches[2],isset($matches[3]) ? $matches[3] : '');
				$line=ltrim(substr($line,strlen($matches[0])));
			}
			if (empty($timesMs)) {
				if (preg_match($idTagRegExp,$line,$matches)) $tags[strtolower($matches[1])]=trim($matches[2]);
				else $untimedLinesCount++;
				continue;
			}
			$timedLinesCount++;
			$voice=NULL;
			if (preg_match($this->voiceMarkerRegExp(),$line,$matches)) {
				$voice=strtolower($matches[1]);
				$line=substr($line,strlen($matches[0]));
			}
			$words=$this->parseLrcWords($line);
			$lineText=$line;
			if ($words!==NULL) {
				$hasWords=TRUE;
				$lineText=trim(preg_replace('/\s{2,}/',' ',preg_replace($this->lrcWordTimeTagRegExp(),'',$line)));
			}
			foreach ($timesMs as $timeMs) {
				$lineWords=NULL;
				if ($words!==NULL) {
					// word timestamps relative to the first occurrence of the line
					$deltaMs=$timeMs-$timesMs[0];
					$lineWords=array();
					foreach ($words as $word) {
						$lineWords[]=array('timeMs'=>$word['timeMs']+$deltaMs,'text'=>$word['text']);
					}
				}
				$lines[]=array('timeMs'=>$timeMs,'text'=>$lineText,'words'=>$lineWords,'voice'=>$voice,'sequence'=>$sequence++);
			}
		}
		if ($timedLinesCount===0 || $timedLinesCount/($timedLinesCount+$untimedLinesCount)<$this->minTimedLinesRatio) return NULL;

		// [offset:+/-ms]: a positive value shows the lyrics earlier
		$offsetMs=isset($tags['offset']) ? (int)$tags['offset'] : 0;
		if ($offsetMs!==0) {
			foreach ($lines as &$line) {
				$line['timeMs']=max(0,$line['timeMs']-$offsetMs);
				if ($line['words']!==NULL) {
					foreach ($line['words'] as &$word) {
						$word['timeMs']=max(0,$word['timeMs']-$offsetMs);
					}
					unset($word);
				}
			}
			unset($line);
		}

		// sorted by time; with equal times the file order is kept
		usort($lines,function($a,$b) {
			if ($a['timeMs']!==$b['timeMs']) return ($a['timeMs']<$b['timeMs']) ? -1 : 1;
			return ($a['sequence']<$b['sequence']) ? -1 : 1;
		});
		foreach ($lines as &$line) {
			unset($line['sequence']);
		}
		unset($line);

		return array(
			'type'=>($hasWords ? self::TYPE_LRC_ENHANCED : self::TYPE_LRC),
			'lines'=>$lines,
			'tags'=>$tags,
		);
	}

	/**
	 * LRC header line: [ar:Artist], [ti:Title], [by:Author], [offset:+200], ...
	 */
	protected function lrcIdTagRegExp() {
		return '/^\[(ar|al|ti|au|by|length|offset|re|tool|ve|la|lang|#)\s*:(.*)\]$/i';
	}

	/**
	 * Voice marker at the start of a line, written by some lyrics downloaders (Apple Music style lyrics,
	 * e.g. "[00:37.795]v1:Text"): who sings the line ("v1", "v2", ... in duets, "v1000" for a group), not part of the lyrics.
	 */
	protected function voiceMarkerRegExp() {
		return '/^(v\d{1,4})\s*:\s*/i';
	}

	protected function lrcWordTimeTagRegExp() {
		return '/<(\d{1,3}):(\d{1,2})(?:[.:](\d{1,3}))?>/';
	}

	/**
	 * Timed words of an enhanced LRC line: <mm:ss.xx>Word <mm:ss.xx>word
	 * @return array|null NULL if the line has no word timestamps
	 */
	protected function parseLrcWords($line) {
		if (!preg_match_all($this->lrcWordTimeTagRegExp(),$line,$matches,PREG_SET_ORDER|PREG_OFFSET_CAPTURE)) return NULL;
		$words=array();
		$lineLength=strlen($line);
		foreach ($matches as $index=>$match) {
			$wordStart=$match[0][1]+strlen($match[0][0]);
			$wordEnd=isset($matches[$index+1]) ? $matches[$index+1][0][1] : $lineLength;
			$wordText=substr($line,$wordStart,$wordEnd-$wordStart);
			if (trim($wordText)==='') continue;	// final timestamp without a word (end of the last word)
			$fraction=(isset($match[3]) && $match[3][1]>=0) ? $match[3][0] : '';
			$words[]=array('timeMs'=>$this->lrcTimeToMs($match[1][0],$match[2][0],$fraction),'text'=>$wordText);
		}
		return $words;
	}

	/**
	 * mm:ss.f / mm:ss.ff / mm:ss.fff -> milliseconds
	 */
	protected function lrcTimeToMs($minutes,$seconds,$fraction) {
		$milliseconds=0;
		if ($fraction!=='') $milliseconds=(int)str_pad(substr($fraction,0,3),3,'0');
		return ((int)$minutes*60+(int)$seconds)*1000+$milliseconds;
	}

	protected function findSidecarLrcFile($filePath) {
		$pathInfo=pathinfo($filePath);
		$basePath=$pathInfo['dirname'].'/'.$pathInfo['filename'];
		foreach (array('.lrc','.LRC') as $extension) {
			$lrcFilePath=$basePath.$extension;
			if (is_file($lrcFilePath) && is_readable($lrcFilePath) && filesize($lrcFilePath)<=$this->sidecarLrcFileMaxSize) return $lrcFilePath;
		}
		return NULL;
	}

	/**
	 * Lyrics to show: the "richest" (lrc_enhanced > lrc > plain), the first one found when equal.
	 * @return int|null
	 */
	protected function preferredLyricsIndex($lyricsList) {
		$typesRank=array(self::TYPE_LRC_ENHANCED=>3,self::TYPE_LRC=>2,self::TYPE_PLAIN=>1);
		$bestIndex=NULL;
		$bestRank=0;
		foreach ($lyricsList as $index=>$lyrics) {
			$rank=$typesRank[$lyrics['type']];
			if ($rank>$bestRank) {
				$bestRank=$rank;
				$bestIndex=$index;
			}
		}
		return $bestIndex;
	}
}
