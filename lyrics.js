/*
 * Lyrics page for moOde.
 * Asks lyrics.php for the MPD status (every second during playback) and, when the track changes, for the lyrics.
 * Between requests the position is estimated with the browser clock,
 * so the current line (and in enhanced LRC the word) is updated continuously.
 * A click on a line of synced lyrics moves the track to that line (lyrics.php?action=seek).
 */
(() => {
	'use strict';

	const API_URL = 'lyrics.php';
	const POLL_ACTIVE_MS = 1000;	// playing and paused: corrects the drift, sees seeks and resume without delay
	const POLL_IDLE_MS = 3000;	// stopped or with MPD unreachable
	const SEEK_THRESHOLD_MS = 1500;	// difference beyond which the position is considered a seek: immediate scrolling
	const USER_SCROLL_PAUSE_MS = 5000;	// after a manual scroll the page stops following the line for this time
	const FONT_SCALE_MIN = 0.7;
	const FONT_SCALE_MAX = 2;
	const FONT_SCALE_STEP = 0.1;
	const FONT_SCALE_STORAGE_KEY = 'moodeLyrics.fontScale';
	const THEME_STORAGE_KEY = 'moodeLyrics.theme';	// moode, light or dark; also read by the script in the <head> of index.html
	const THEME_LABELS = {
		moode: 'moOde theme',
		light: 'Light theme',
		dark: 'Dark theme'
	};
	// moOde endpoint on the same server (the page is in /lyrics/): accent color and theme of the moOde interface
	const MOODE_CONFIG_URL = '../command/cfg-table.php';
	const MOODE_STYLE_STORAGE_KEY = 'moodeLyrics.moodeStyle';	// last colors read from moOde, also read by the script in the <head>
	// copy of themeToColors() in moOde's playerlib.js (moOde 10.3.7); unknown names = Alizarin, as in moOde
	const MOODE_ACCENT_COLORS = {
		Alizarin: '#c0392b', Amethyst: '#8e44ad', Berry: '#B53471', Bluejeans: '#1a439c', BlueLED: '#005AFD',
		Carrot: '#d35400', Emerald: '#27ae60', Fallenleaf: '#cb8c3e', Grass: '#7ead49', Herb: '#317589',
		Lavender: '#876dc6', Lipstick: '#eb2f06', Moss: '#218c74', River: '#2980b9', Rose: '#c1649b',
		Silver: '#999999', Turquoise: '#16a085'
	};
	const MOODE_DEFAULT_ACCENT = 'Alizarin';
	// properties set by moodeThemeVars()
	const MOODE_THEME_PROPERTIES = ['color-scheme', '--bg', '--bg-header', '--text', '--text-dim', '--text-past', '--border', '--button-bg', '--button-bg-hover'];
	const TYPE_LABELS = {
		lrc_enhanced: 'synced word by word',
		lrc: 'synced',
		plain: 'plain text'
	};
	const STATE_LABELS = {
		play: '▶ Playing',
		pause: '❚❚ Paused',
		stop: '■ Stopped'
	};
	// file format from the extension, used until lyrics.php has read the file (or if it cannot):
	// .m4a/.mp4 are left out because they can be ALAC or AAC (lyrics.php tells them apart)
	const EXTENSION_FORMATS = {
		flac: 'FLAC', mp3: 'MP3', wav: 'WAV', aif: 'AIFF', aiff: 'AIFF', dsf: 'DSF', dff: 'DFF',
		ogg: 'OGG', oga: 'OGG', opus: 'OPUS', wv: 'WV', ape: 'APE', alac: 'ALAC', aac: 'AAC', mpc: 'MPC'
	};

	const el = {
		title: document.getElementById('songTitle'),
		meta: document.getElementById('songMeta'),
		audio: document.getElementById('songAudio'),
		formatBadge: document.getElementById('formatBadge'),
		audioText: document.getElementById('audioText'),
		state: document.getElementById('playerState'),
		time: document.getElementById('playerTime'),
		progress: document.getElementById('progressBar'),
		chooser: document.getElementById('lyricsChooser'),
		follow: document.getElementById('followButton'),
		smaller: document.getElementById('smallerButton'),
		bigger: document.getElementById('biggerButton'),
		theme: document.getElementById('themeButton'),
		lyrics: document.getElementById('lyrics')
	};
	const reducedMotion = window.matchMedia('(prefers-reduced-motion: reduce)');
	const prefersLight = window.matchMedia('(prefers-color-scheme: light)');

	let status = null;	// last response of lyrics.php?action=status
	let statusReceivedAt = 0;	// estimated performance.now() at the time the position was read
	let songKey = null;	// "songId|file" of the track whose lyrics are loaded
	let lyricsResult = null;	// response of lyrics.php?file=…
	let fileFormat = null;	// audio format read by lyrics.php for the current track (FLAC, ALAC, AAC, ...)
	let lines = [];	// lines of the synced lyrics shown (empty for plain text)
	let lineElements = [];
	let currentLine = -1;
	let sungWords = -1;
	let snapScroll = false;
	let userScrolledAt = -Infinity;
	let following = true;
	let pollTimer = null;
	let pollInProgress = false;
	let pendingSeeks = 0;	// seek requests sent and not answered yet
	let statusValidFrom = 0;	// status requests started before this time (performance.now()) are discarded: they may predate a seek
	let frameRequested = false;
	let renderedTime = null;
	let fontScale = 1;
	let themePreference = null;	// theme chosen with the button (moode, light, dark), null = never chosen
	let moodeStyle = null;	// colors read from moOde: { accent, vars } (see loadMoodeStyle()), null if not available

	// ---------- MPD status ----------

	async function poll() {
		if (pollInProgress) return;
		pollInProgress = true;
		clearTimeout(pollTimer);
		pollTimer = null;
		let nextPollMs = POLL_IDLE_MS;
		const requestStartedAt = performance.now();
		try {
			const response = await fetch(API_URL + '?action=status', { cache: 'no-store' });
			const data = await response.json();
			if (pendingSeeks > 0) {
				nextPollMs = POLL_ACTIVE_MS;	// read during a seek: discarded, seekTo() asks again when the seek is done
			} else if (requestStartedAt < statusValidFrom) {
				nextPollMs = 50;	// read before the seek: discarded, asked again at once
			} else if (data.ok) {
				// MPD reads the position roughly halfway through the request
				applyStatus(data, (requestStartedAt + performance.now()) / 2);
				if (data.state === 'play' || data.state === 'pause') nextPollMs = POLL_ACTIVE_MS;
			} else {
				showConnectionError(data.error || 'MPD unreachable');
			}
		} catch (error) {
			showConnectionError('lyrics.php unreachable');
		} finally {
			pollInProgress = false;
		}
		if (!document.hidden) pollTimer = setTimeout(poll, nextPollMs);
	}

	function applyStatus(data, receivedAt) {
		const key = songKeyOf(data);
		if (status && status.state === 'play' && key === songKey && Math.abs(positionAt(receivedAt) - data.elapsedMs) > SEEK_THRESHOLD_MS) {
			snapScroll = true;
		}
		status = data;
		statusReceivedAt = receivedAt;
		if (key !== songKey) {
			songKey = key;
			fileFormat = null;
			loadLyrics(data, key);
		}
		renderHeader();
		el.lyrics.classList.toggle('is-seekable', canSeek());
		scheduleFrame();
	}

	function songKeyOf(data) {
		return data.songId === null ? null : data.songId + '|' + data.file;
	}

	function positionAt(time) {
		if (!status) return 0;
		let position = status.elapsedMs;
		if (status.state === 'play') position += time - statusReceivedAt;
		if (status.durationMs !== null) position = Math.min(position, status.durationMs);
		return Math.max(0, position);
	}

	function showConnectionError(message) {
		status = null;
		songKey = null;
		lyricsResult = null;
		fileFormat = null;
		el.title.textContent = 'Lyrics';
		el.meta.textContent = message;
		el.meta.hidden = false;
		el.audio.hidden = true;
		el.state.textContent = '';
		el.time.textContent = '';
		renderedTime = null;
		el.progress.style.transform = 'scaleX(0)';
		el.chooser.hidden = true;
		el.lyrics.classList.remove('is-seekable');
		document.title = 'Lyrics';
		showMessage(message + '. Retrying shortly.');
	}

	// ---------- click on a line: seek ----------

	// only while playing or paused: MPD does not seek a stopped player
	function canSeek() {
		return !!status && status.songId !== null && (status.state === 'play' || status.state === 'pause');
	}

	function onLyricsClick(event) {
		if (!lines.length || !canSeek()) return;
		const index = lineElements.indexOf(event.target.closest('.line'));
		if (index < 0) return;
		const selection = window.getSelection();
		if (selection && !selection.isCollapsed) return;	// text being selected, not a click on the line
		seekTo(lines[index].timeMs);
	}

	async function seekTo(positionMs) {
		const songId = status.songId;
		// the line is shown at once, the next status confirms or corrects it
		status.elapsedMs = positionMs;
		statusReceivedAt = performance.now();
		updateHighlight(positionMs);
		resumeFollowing();
		scheduleFrame();
		pendingSeeks++;
		try {
			const body = new URLSearchParams({ songId: String(songId), positionMs: String(Math.round(positionMs)) });
			await fetch(API_URL + '?action=seek', { method: 'POST', body, cache: 'no-store' });
		} catch (error) {
			// not sent: the next status brings the position back
		} finally {
			pendingSeeks--;
			statusValidFrom = performance.now();
		}
		poll();
	}

	// ---------- header ----------

	function renderHeader() {
		const fileName = status.file ? status.file.split('/').pop() : '';
		const title = status.title || status.name || fileName || 'No track';
		el.title.textContent = title;
		document.title = status.songId === null ? 'Lyrics' : title + ' · Lyrics';
		const meta = [];
		if (status.name && status.title) meta.push(status.name);
		if (status.artist) meta.push(status.artist);
		if (status.album) meta.push(status.album);
		el.meta.textContent = meta.join(' · ');
		el.meta.hidden = !meta.length;
		const format = fileFormat || formatFromExtension(status);
		const audio = formatAudio(status.audio);
		el.formatBadge.textContent = format;
		el.formatBadge.hidden = !format;
		el.audioText.textContent = audio;
		el.audio.hidden = !format && !audio;
		el.state.textContent = STATE_LABELS[status.state] || '';
		el.state.dataset.state = status.state;
	}

	function renderProgress(position) {
		const timeText = formatTime(position) + (status.durationMs ? ' / ' + formatTime(status.durationMs) : '');
		if (timeText !== renderedTime) {
			renderedTime = timeText;
			el.time.textContent = timeText;
		}
		const ratio = status.durationMs ? Math.min(1, position / status.durationMs) : 0;
		el.progress.style.transform = 'scaleX(' + ratio + ')';
	}

	function formatTime(milliseconds) {
		const seconds = Math.floor(milliseconds / 1000);
		return Math.floor(seconds / 60) + ':' + String(seconds % 60).padStart(2, '0');
	}

	// MPD format: "96000:24:2", "192000:f:2" (floating point), "dsd64:2"
	function formatAudio(audio) {
		if (!audio) return '';
		const pcm = /^(\d+):(\d+|f):\d+$/.exec(audio);
		if (pcm) {
			const kHz = (Number(pcm[1]) / 1000).toLocaleString('en-US', { maximumFractionDigits: 1 });
			return kHz + ' kHz · ' + (pcm[2] === 'f' ? '32 bit float' : pcm[2] + ' bit');
		}
		const dsd = /^(dsd\d+):\d+$/i.exec(audio);
		return dsd ? dsd[1].toUpperCase() : '';
	}

	// library files only: for radio and streams the URL extension says nothing reliable
	function formatFromExtension(data) {
		if (!data.hasFile || !data.file) return '';
		const match = /\.([a-z0-9]+)$/i.exec(data.file);
		return (match && EXTENSION_FORMATS[match[1].toLowerCase()]) || '';
	}

	// ---------- lyrics ----------

	async function loadLyrics(data, key) {
		lyricsResult = null;
		el.chooser.hidden = true;
		if (key === null) {
			showMessage('The queue is empty.');
			return;
		}
		if (!data.hasFile) {
			showMessage('This track is not a library file (radio, streaming or UPnP): there are no lyrics to read.');
			return;
		}
		showMessage('Reading lyrics…');
		let result;
		try {
			const response = await fetch(API_URL + '?file=' + encodeURIComponent(data.file), { cache: 'no-store' });
			result = await response.json();
		} catch (error) {
			if (key === songKey) {
				songKey = null;	// retried with the next status
				showMessage('Could not read the lyrics: retrying shortly.');
			}
			return;
		}
		if (key !== songKey) return;	// the track changed in the meantime
		if (result.audioFormat) {
			fileFormat = result.audioFormat;
			if (status) renderHeader();
		}
		if (!result.ok) {
			showMessage('Lyrics not readable: ' + (result.error || 'unknown error') + '.');
			return;
		}
		if (!result.lyrics.length) {
			showMessage('This track has no lyrics.');
			return;
		}
		lyricsResult = result;
		const index = result.preferredIndex === null ? 0 : result.preferredIndex;
		fillChooser(result.lyrics, index);
		showLyrics(index);
	}

	function fillChooser(lyricsList, selectedIndex) {
		el.chooser.replaceChildren(...lyricsList.map((lyrics, index) => {
			const option = document.createElement('option');
			option.value = String(index);
			option.textContent = chooserLabel(lyrics);
			return option;
		}));
		el.chooser.value = String(selectedIndex);
		el.chooser.hidden = lyricsList.length < 2;
	}

	function chooserLabel(lyrics) {
		const parts = [TYPE_LABELS[lyrics.type] || lyrics.type];
		parts.push(lyrics.source === 'lrcfile' ? '.lrc file' : lyrics.key.toUpperCase());
		if (lyrics.language) parts.push(lyrics.language);
		return parts.join(' · ');
	}

	function showLyrics(index) {
		const lyrics = lyricsResult.lyrics[index];
		resetLines();
		if (lyrics.type === 'plain' || !lyrics.lines) {
			const text = document.createElement('p');
			text.className = 'plain';
			text.textContent = lyrics.plainText;
			el.lyrics.replaceChildren(text);
			window.scrollTo(0, 0);
			return;
		}
		lineElements = lyrics.lines.map((line) => {
			const paragraph = document.createElement('p');
			paragraph.className = 'line';
			if (line.words && line.words.length) {
				line.words.forEach((word) => {
					const span = document.createElement('span');
					span.className = 'word';
					span.textContent = word.text;
					paragraph.append(span);
				});
			} else if (line.text === '') {
				paragraph.textContent = '♪';	// instrumental break
				paragraph.classList.add('line--instrumental');
			} else {
				paragraph.textContent = line.text;
			}
			return paragraph;
		});
		lines = lyrics.lines;
		el.lyrics.classList.add('is-synced');
		el.lyrics.replaceChildren(...lineElements);
		snapScroll = true;
		if (status) updateHighlight(positionAt(performance.now()));
		if (currentLine < 0) window.scrollTo(0, 0);
		updateFollowButton();
	}

	function showMessage(text) {
		resetLines();
		const message = document.createElement('p');
		message.className = 'message';
		message.textContent = text;
		el.lyrics.replaceChildren(message);
		updateFollowButton();
	}

	function resetLines() {
		lines = [];
		lineElements = [];
		currentLine = -1;
		sungWords = -1;
		el.lyrics.classList.remove('is-synced');
	}

	// ---------- current line and word ----------

	function scheduleFrame() {
		if (frameRequested) return;
		frameRequested = true;
		requestAnimationFrame(frame);
	}

	function frame() {
		frameRequested = false;
		if (!status) return;
		const position = positionAt(performance.now());
		renderProgress(position);
		if (lines.length) updateHighlight(position);
		updateFollowing();
		if (status.state === 'play' && !document.hidden) scheduleFrame();
	}

	function updateHighlight(position) {
		const index = lineIndexAt(position);
		if (index !== currentLine) {
			lineElements.forEach((element, i) => {
				element.classList.toggle('is-past', i < index);
				element.classList.toggle('is-current', i === index);
			});
			currentLine = index;
			sungWords = -1;
			if (following) scrollToCurrentLine();
		}
		const words = index >= 0 ? lines[index].words : null;
		if (words && words.length) {
			let count = 0;
			while (count < words.length && words[count].timeMs <= position) count++;
			if (count !== sungWords) {
				Array.from(lineElements[index].children).forEach((span, i) => span.classList.toggle('is-sung', i < count));
				sungWords = count;
			}
		}
	}

	// last line with time <= position, -1 before the first line (lines are sorted by time)
	function lineIndexAt(position) {
		let low = 0;
		let high = lines.length - 1;
		let found = -1;
		while (low <= high) {
			const middle = (low + high) >> 1;
			if (lines[middle].timeMs <= position) {
				found = middle;
				low = middle + 1;
			} else {
				high = middle - 1;
			}
		}
		return found;
	}

	function scrollToCurrentLine() {
		const target = lineElements[currentLine >= 0 ? currentLine : 0];
		if (!target) return;
		target.scrollIntoView({ block: 'center', behavior: (snapScroll || reducedMotion.matches) ? 'auto' : 'smooth' });
		snapScroll = false;
	}

	// ---------- manual scrolling and "Follow" button ----------

	function onUserScroll() {
		if (!lines.length) return;
		userScrolledAt = performance.now();
		if (following) {
			following = false;
			updateFollowButton();
		}
	}

	function updateFollowing() {
		if (following || performance.now() - userScrolledAt < USER_SCROLL_PAUSE_MS) return;
		resumeFollowing();
	}

	function resumeFollowing() {
		userScrolledAt = -Infinity;
		following = true;
		updateFollowButton();
		if (lines.length) scrollToCurrentLine();
	}

	function updateFollowButton() {
		el.follow.hidden = following || !lines.length;
	}

	// ---------- text size ----------

	function setFontScale(value, save) {
		fontScale = Math.min(FONT_SCALE_MAX, Math.max(FONT_SCALE_MIN, Math.round(value * 10) / 10));
		document.documentElement.style.setProperty('--font-scale', String(fontScale));
		el.smaller.disabled = fontScale <= FONT_SCALE_MIN;
		el.bigger.disabled = fontScale >= FONT_SCALE_MAX;
		if (save) storeItem(FONT_SCALE_STORAGE_KEY, String(fontScale));
		if (lines.length && following) {
			snapScroll = true;
			scrollToCurrentLine();
		}
	}

	// ---------- themes and moOde colors ----------

	// theme shown: the one chosen with the button; otherwise (or if the moOde theme is chosen but not available)
	// the moOde theme, if available, else the device theme, also when it changes
	function effectiveTheme() {
		if (themePreference === 'light' || themePreference === 'dark') return themePreference;
		if (moodeStyle && moodeStyle.vars) return 'moode';
		return prefersLight.matches ? 'light' : 'dark';
	}

	function applyTheme() {
		const theme = effectiveTheme();
		const root = document.documentElement;
		MOODE_THEME_PROPERTIES.forEach((name) => root.style.removeProperty(name));
		if (theme === 'moode') {
			Object.keys(moodeStyle.vars).forEach((name) => root.style.setProperty(name, moodeStyle.vars[name]));
		}
		if (moodeStyle && moodeStyle.accent) root.style.setProperty('--accent', moodeStyle.accent);
		else root.style.removeProperty('--accent');
		root.setAttribute('data-theme', theme);
		// the button switches to the next theme: moOde (if available) -> light -> dark -> ...
		const themes = (moodeStyle && moodeStyle.vars) ? ['moode', 'light', 'dark'] : ['light', 'dark'];
		const next = themes[(themes.indexOf(theme) + 1) % themes.length];
		el.theme.dataset.next = next;
		el.theme.setAttribute('aria-label', THEME_LABELS[next]);
		el.theme.title = THEME_LABELS[next];
	}

	function chooseNextTheme() {
		themePreference = el.theme.dataset.next;
		storeItem(THEME_STORAGE_KEY, themePreference);
		applyTheme();
	}

	// accent color and theme of the moOde interface; if they cannot be read (not on moOde, moOde changed) the page keeps its own colors
	async function loadMoodeStyle() {
		let values;
		try {
			values = await Promise.all([
				fetchJson(MOODE_CONFIG_URL + '?cmd=get_cfg_system_value&param=accent_color'),
				fetchJson(MOODE_CONFIG_URL + '?cmd=get_cfg_system_value&param=themename'),
				fetchJson(MOODE_CONFIG_URL + '?cmd=get_theme_name')
			]);
		} catch (error) {
			return;	// network error: the colors in use stay, new attempt when the page becomes visible again
		}
		const [accentName, themeName, themes] = values;
		const style = { accent: null, vars: null };
		if (typeof accentName === 'string') style.accent = MOODE_ACCENT_COLORS[accentName] || MOODE_ACCENT_COLORS[MOODE_DEFAULT_ACCENT];
		if (typeof themeName === 'string' && Array.isArray(themes)) {
			const row = themes.find((theme) => theme && theme.theme_name === themeName);
			if (row) style.vars = moodeThemeVars(row);
		}
		if (style.accent || style.vars) {
			moodeStyle = style;
			storeItem(MOODE_STYLE_STORAGE_KEY, JSON.stringify(style));
		} else {
			moodeStyle = null;
			removeItem(MOODE_STYLE_STORAGE_KEY);
		}
		applyTheme();
	}

	// JSON response, undefined if the server answers with an error or not with JSON (fetch() throws only for network errors)
	async function fetchJson(url) {
		const response = await fetch(url, { cache: 'no-store' });
		if (!response.ok) return undefined;
		try {
			return await response.json();
		} catch (error) {
			return undefined;
		}
	}

	// page colors from a row of the moOde cfg_theme table: tx_color "ddd" (hex), bg_color "32,32,32" (rgb)
	function moodeThemeVars(row) {
		const background = String(row.bg_color || '').split(',').map((value) => Number(value.trim()));
		const text = parseHexColor(row.tx_color);
		if (background.length !== 3 || background.some((value) => !Number.isInteger(value) || value < 0 || value > 255) || !text) return null;
		const [red, green, blue] = background;
		const isLight = (red * 299 + green * 587 + blue * 114) / 1000 > 127;	// same rule as moOde (getYIQ())
		const bg = red + ',' + green + ',' + blue;
		const tx = text.join(',');
		const shade = isLight ? '0,0,0' : '255,255,255';
		return {
			'color-scheme': isLight ? 'light' : 'dark',
			'--bg': 'rgb(' + bg + ')',
			'--bg-header': 'rgba(' + bg + ',0.9)',
			'--text': 'rgb(' + tx + ')',
			// moOde backgrounds are often mid-tones: less transparency than in the light and dark themes
			'--text-dim': 'rgba(' + tx + ',0.55)',
			'--text-past': 'rgba(' + tx + ',0.35)',
			'--border': 'rgba(' + shade + ',0.12)',
			'--button-bg': 'rgba(' + shade + (isLight ? ',0.06)' : ',0.1)'),
			'--button-bg-hover': 'rgba(' + shade + (isLight ? ',0.12)' : ',0.18)')
		};
	}

	// "ddd" or "dddddd" -> [221, 221, 221], null if not valid
	function parseHexColor(value) {
		const match = /^#?([0-9a-f]{3}|[0-9a-f]{6})$/i.exec(String(value || '').trim());
		if (!match) return null;
		const hex = match[1].length === 3 ? match[1].replace(/./g, '$&$&') : match[1];
		return [0, 2, 4].map((index) => parseInt(hex.substr(index, 2), 16));
	}

	// ---------- browser storage ----------

	function readItem(key) {
		try {
			return localStorage.getItem(key);
		} catch (error) {
			return null;	// storage not available: defaults
		}
	}

	function storeItem(key, value) {
		try {
			localStorage.setItem(key, value);
		} catch (error) {
			// preference not saved (private browsing or storage disabled)
		}
	}

	function removeItem(key) {
		try {
			localStorage.removeItem(key);
		} catch (error) {
			// storage not available
		}
	}

	// ---------- startup ----------

	const storedFontScale = parseFloat(readItem(FONT_SCALE_STORAGE_KEY));
	setFontScale(Number.isFinite(storedFontScale) ? storedFontScale : 1, false);
	const storedTheme = readItem(THEME_STORAGE_KEY);
	if (THEME_LABELS[storedTheme]) themePreference = storedTheme;
	try {
		const storedStyle = JSON.parse(readItem(MOODE_STYLE_STORAGE_KEY));
		if (storedStyle && (storedStyle.accent || storedStyle.vars)) moodeStyle = storedStyle;	// same colors as the script in the <head>, until loadMoodeStyle()
	} catch (error) {
		// invalid data: ignored
	}
	applyTheme();

	el.smaller.addEventListener('click', () => setFontScale(fontScale - FONT_SCALE_STEP, true));
	el.bigger.addEventListener('click', () => setFontScale(fontScale + FONT_SCALE_STEP, true));
	el.theme.addEventListener('click', chooseNextTheme);
	prefersLight.addEventListener('change', applyTheme);
	el.chooser.addEventListener('change', () => showLyrics(Number(el.chooser.value)));
	el.follow.addEventListener('click', resumeFollowing);
	el.lyrics.addEventListener('click', onLyricsClick);
	window.addEventListener('wheel', onUserScroll, { passive: true });
	window.addEventListener('touchmove', onUserScroll, { passive: true });
	window.addEventListener('keydown', (event) => {
		if (['ArrowUp', 'ArrowDown', 'PageUp', 'PageDown', 'Home', 'End', ' '].includes(event.key)) onUserScroll();
	});
	document.addEventListener('visibilitychange', () => {
		if (document.hidden) {
			clearTimeout(pollTimer);
			pollTimer = null;
		} else {
			poll();
			loadMoodeStyle();	// moOde colors may have changed in the meantime
		}
	});

	poll();
	loadMoodeStyle();
})();
