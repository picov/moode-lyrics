# moOde song lyrics reader

Shows the lyrics of the [moOde](https://moodeaudio.org) currently playing track in a separate web page.

Supports plain and synchronised lyrics, embedded in the track file or read from an `.lrc` file with the same name next to it (it does not fetch lyrics from online services). With synchronised lyrics the current line is highlighted (word by word with enhanced LRC), and a tap on a line moves the track to that line.

It is designed to be as independent of moOde as possible, so that it keeps working across moOde versions (and probably OTA updates):

- it talks directly to MPD to get the playback status and the file path of the current track

- it includes the getID3 library by James Heinrich to read the tags of many file formats (instead of relying on moOde's Zend_Media)

- from moOde it only reads the accent color and the theme, to match the current UI (falling back to its own light and dark themes)

- all the code lives in its own folder, `lyrics`, in the web document root

- the optional integration with the moOde UI uses an nginx hook that does not change any moOde file

- it works with PHP 7.4 and 8.x, so it should also run on older moOde versions based on PHP 7.4 (tested on moOde 10.3.7)

## Screenshots

<img title="" src="screenshots/lyrics-page.png" alt="Synchronised lyrics, dark theme" width="649" /> 

## Installation on moOde

1. Log in to moOde with ssh and go to its web folder:

```
ssh <user>@<MOODE_HOST_IP>
cd /var/www
```

2. Download the required files (getID3 included) into `/var/www/lyrics/`:

```
sudo mkdir -p lyrics
curl -sL https://github.com/picov/moode-lyrics/archive/refs/heads/main.tar.gz | sudo tar xz --no-same-owner -C lyrics --strip-components=1
```

3. Play a track and open **`http://<MOODE_HOST_IP>/lyrics/`** from any device on the same network (PC, Mac, phone or tablet).

## Optional: integration with the moOde UI

<img src="screenshots/lyrics-button1.png" title="" alt="immagine" width="441" />

<img title="" src="screenshots/lyrics-button2.png" alt="s" width="671" />

To add a "Lyrics" link with a microphone icon to the moOde UI (in the playback panel and in the playbar), shown only when the current track has lyrics:

```
sudo cp /var/www/lyrics/nginx/moode-lyrics-hook.conf /etc/nginx/sites-enabled/
sudo nginx -t && sudo systemctl reload nginx
```

NOTE:
since I don't know of a better or officially supported way to add a plugin to moOde, this small nginx hook adds the script

`<script src="/lyrics/moode-hook.js" defer></script>`

to every moOde page (just before the closing `</head>` tag), without changing any moOde file.

## Uninstall

```
sudo rm -f /etc/nginx/sites-enabled/moode-lyrics-hook.conf && sudo systemctl reload nginx
sudo rm -rf /var/www/lyrics
```

## License

GPL-3.0 (see `LICENSE`).

It includes getID3 by James Heinrich (`getid3/`, v1.9.28, unchanged), which is released under several licenses (GNU GPL, GNU LGPL, Mozilla MPL: see `getid3/license.txt`) and is used here under the GNU GPL v3.
