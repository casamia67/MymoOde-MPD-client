<?php
error_reporting(0);
ini_set('display_errors', 0);

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-cache, must-revalidate');

@ini_set('max_execution_time', '300');
@ini_set('memory_limit', '128M');

define('HIFI_CACHE_DIR', '/var/www/vumeter/cache');
define('HIFI_DEFAULT_SETTINGS', '/var/www/vumeter/cache/default_settings.json');
define('MOODE_DB_PATH', '/var/local/www/db/moode-sqlite3.db');

$action = $_GET['action'] ?? 'status';

$no_mpd_actions = [
    'sys_control', 'sys_optimize', 'get_default_settings', 'set_default_settings', 
    'save_client_settings', 'get_client_settings', 'delete_client_settings', 
    'set_custom_cover', 'download_web_cover', 'check_first_run', 'install_dependencies'
];

$socket = null;

$is_squeeze_command = (in_array($action, ['command', 'queue'], true) && is_squeezelite_active());

if (!in_array($action, $no_mpd_actions) && $action !== 'status' && !$is_squeeze_command) {
    $socket = @fsockopen('127.0.0.1', 6600, $errno, $errstr, 2);
    if (!$socket) {
        echo json_encode(['success' => false, 'error' => 'MPD Offline o Rifiutato']);
        exit;
    }
    fgets($socket);
}

function parse_lms_cli_fields($raw) {
    $fields = array();

    $raw = trim((string)$raw);

    // Divide la risposta nei singoli campi codificati
    $tokens = preg_split('/\s+/', $raw);

    foreach ($tokens as $token) {

        // I campi LMS hanno il separatore codificato %3A
        $pos = stripos($token, '%3A');

        if ($pos === false) {
            continue;
        }

        $key = strtolower(rawurldecode(substr($token, 0, $pos)));
        $value = rawurldecode(substr($token, $pos + 3));

        if ($key !== '') {
            $fields[$key] = $value;
        }
    }

    return $fields;
}

function get_lms_cli_port() {
    $default = 9091;
    if (!file_exists(HIFI_DEFAULT_SETTINGS)) return $default;

    $settings = json_decode(@file_get_contents(HIFI_DEFAULT_SETTINGS), true);
    if (!is_array($settings) || !isset($settings['lmsCliPort'])) return $default;

    $port = filter_var($settings['lmsCliPort'], FILTER_VALIDATE_INT);
    return ($port !== false && $port >= 1 && $port <= 65535) ? $port : $default;
}

function lms_cli_command($command, $timeout = 1.5) {
    $errno = 0; $errstr = '';
    $fp = @fsockopen('127.0.0.1', get_lms_cli_port(), $errno, $errstr, $timeout);
    if (!$fp) return '';
    stream_set_timeout($fp, 2);
    fwrite($fp, $command . "\n");
    $response = '';
    while (!feof($fp)) {
        $line = fgets($fp, 8192);
        if ($line === false) break;
        $response .= $line;
        if (strpos($response, "\n") !== false) break;
    }
    fclose($fp);
    return trim($response);
}

function is_squeezelite_active() {
    $moode_player = '';

    $file = '/var/local/www/currentsong.txt';
    if (file_exists($file)) {
        $lines = @file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        if ($lines) {
            foreach ($lines as $line) {
                $parts = explode('=', $line, 2);
                if (count($parts) === 2 && trim($parts[0]) === 'player') {
                    $moode_player = strtoupper(trim($parts[1]));
                    break;
                }
            }
        }
    }

    $squeeze_process = trim((string)@shell_exec('pgrep -f "[s]queezelite" 2>/dev/null')) !== '';

    return in_array($moode_player, ['SQM', 'SQUEEZELITE'], true) || $squeeze_process;
}

function get_lms_now_playing($player_id = '') {

    $players_raw = lms_cli_command('players 0 100 0');

    if ($players_raw === '') {
        return null;
    }

    $players = parse_lms_cli_fields($players_raw);

    if ($player_id === '' || !preg_match('/^[0-9a-f]{2}(:[0-9a-f]{2}){5}$/i', $player_id)) {
        $requested_name = $player_id;
        $player_id = $players['playerid'] ?? '';

        if (
            $requested_name !== '' &&
            !empty($players['name']) &&
            strcasecmp($players['name'], $requested_name) !== 0
        ) {
            return null;
        }
    }

    if ($player_id === '') {
        return null;
    }

    // Prima richiesta: recupera lo stato e l'indice corrente
    $response = lms_cli_command(
        $player_id . ' status 0 1 tags:abcdefghijklmopqrstuvwxyz'
    );

    if ($response === '') {
        return null;
    }

    $fields = parse_lms_cli_fields($response);

    if (empty($fields)) {
        return null;
    }

    // Legge l'indice effettivo del brano in riproduzione
    $current_index = isset($fields['playlist_cur_index'])
        ? intval($fields['playlist_cur_index'])
        : 0;

    // Seconda richiesta: recupera i metadati del brano corrente
    $track_response = lms_cli_command(
        $player_id . ' status ' . $current_index . ' 1 tags:abcdefghijklmopqrstuvwxyz'
    );

    if ($track_response !== '') {
        $track_fields = parse_lms_cli_fields($track_response);

        if (!empty($track_fields['title'])) {
            $fields = array_merge($fields, $track_fields);
        }
    }

    return array(
        'fields' => $fields,
        'player' => array(
            'name' => $players['name'] ?? 'Moodeaudio',
            'playerid' => $player_id
        )
    );
}

function get_alsa_dac_info() {
    $format = ''; $rate = '';
    $hw_files = glob('/proc/asound/card*/pcm*p/sub0/hw_params');
    if (is_array($hw_files)) foreach ($hw_files as $path) {
        $content = @file_get_contents($path);
        if ($content && strpos($content, 'format:') !== false && strpos($content, 'closed') === false) {
            if (preg_match('/^format:\s*(\w+)/m', $content, $m)) $format = $m[1];
            if (preg_match('/^rate:\s*(\d+)/m', $content, $m)) $rate = $m[1];
            if ($format || $rate) break;
        }
    }
    return [$format, $rate];
}

function send_mpd_command($socket, $command) {
    fwrite($socket, $command . "\n");
    $response = '';
    while (!feof($socket)) {
        $line = fgets($socket);
        if ($line === false || strncasecmp($line, 'OK', 2) === 0 || strncasecmp($line, 'ACK', 3) === 0) break;
        $response .= $line;
    }
    return $response;
}

function get_cache_file_path($key) {
    if (!is_dir(HIFI_CACHE_DIR)) @mkdir(HIFI_CACHE_DIR, 0775, true);
    return HIFI_CACHE_DIR . '/' . md5($key) . '.json';
}

function get_cached_data($key, $ttl_seconds, $callback) {
    $file = get_cache_file_path($key);
    if (file_exists($file) && (time() - filemtime($file)) < $ttl_seconds) {
        $cached = json_decode(@file_get_contents($file), true);
        if ($cached !== null) return $cached;
    }
    $data = $callback();
    @file_put_contents($file, json_encode($data));
    return $data;
}

function get_moode_db() {
    if (file_exists(MOODE_DB_PATH)) {
        $db = new SQLite3(MOODE_DB_PATH);
        $db->busyTimeout(2000);
        return $db;
    }
    return null;
}

function get_cached_cover_url($file) {
    if (empty($file)) return '';
    if (strpos($file, 'http://') === 0 || strpos($file, 'https://') === 0) return '';

    $dir_path = dirname($file);
    $file_base = pathinfo($file, PATHINFO_FILENAME);
    $rel_dir = ltrim($dir_path, '/');
    $encoded_dir = implode('/', array_map('rawurlencode', explode('/', $rel_dir)));
    $hash = md5($rel_dir);
    
    $path_upper = strtoupper($file);
    $is_radio = (strpos($path_upper, 'RADIO') !== false || strpos($path_upper, 'WEBRADIO') !== false);
    $is_playlist = (substr($path_upper, -4) === '.M3U' || substr($path_upper, -4) === '.PLS' || substr($path_upper, -5) === '.M3U8');

    if ($is_playlist && @file_exists('/var/local/www/imagesw/playlist-covers/' . $file_base . '.jpg')) {
        return '/imagesw/playlist-covers/' . rawurlencode($file_base) . '.jpg';
    }

    if (!$is_radio && !$is_playlist) {
        if (@file_exists('/var/local/www/imagesw/thmcache/' . $hash . '.jpg')) return '/imagesw/thmcache/' . $hash . '.jpg';
        if (@file_exists(HIFI_CACHE_DIR . '/' . $hash . '.jpg')) return 'cache/' . $hash . '.jpg';
        if (@file_exists(HIFI_CACHE_DIR . '/' . $hash . '.jpeg')) return 'cache/' . $hash . '.jpeg';
        if (@file_exists(HIFI_CACHE_DIR . '/' . $hash . '.png')) return 'cache/' . $hash . '.png';
    }

    $abs_dir = '/mnt/MPD/' . $rel_dir;
    if (!is_dir($abs_dir)) $abs_dir = '/var/lib/mpd/music/' . $rel_dir;

    if ($is_radio) {
        $radio_search_names = [$file_base, basename($file)];
        foreach ($radio_search_names as $r_name) {
            if (empty($r_name)) continue;
            $clean_r_name = pathinfo($r_name, PATHINFO_FILENAME);
            if (@file_exists('/var/local/www/imagesw/radio-logos/thumbs/' . $clean_r_name . '.jpg')) return '/imagesw/radio-logos/thumbs/' . rawurlencode($clean_r_name) . '.jpg';
            if (@file_exists('/var/local/www/imagesw/radio-logos/' . $clean_r_name . '.jpg')) return '/imagesw/radio-logos/' . rawurlencode($clean_r_name) . '.jpg';
            if (@file_exists('/var/local/www/imagesw/rb-logos/thumbs/' . $clean_r_name . '.jpg')) return '/imagesw/rb-logos/thumbs/' . rawurlencode($clean_r_name) . '.jpg';
            if (@file_exists('/var/local/www/imagesw/rb-logos/' . $clean_r_name . '.jpg')) return '/imagesw/rb-logos/' . rawurlencode($clean_r_name) . '.jpg';
            if (@file_exists('/var/local/www/imagesw/rb-logos/' . $clean_r_name . '.png')) return '/imagesw/rb-logos/' . rawurlencode($clean_r_name) . '.png';
        }
    }

    if (is_dir($abs_dir)) {
        $specific_imgs = [$file_base . '.jpg', $file_base . '.png', $file_base . '.jpeg', $file_base . '.gif', $file_base . '.JPG', $file_base . '.PNG'];
        foreach ($specific_imgs as $s_img) {
            if (@file_exists($abs_dir . '/' . $s_img)) return '/coverart.php/' . $encoded_dir . '/' . rawurlencode($s_img);
        }
        $std_names = ['thumb.jpg', 'thumb.png', 'Thumb.jpg', 'Thumb.png', 'folder.jpg', 'cover.jpg', 'front.jpg', 'folder.png', 'cover.png', 'Folder.jpg', 'Cover.jpg', 'Front.jpg'];
        foreach($std_names as $std) {
            if (@file_exists($abs_dir . '/' . $std)) return '/coverart.php/' . $encoded_dir . '/' . rawurlencode($std);
        }
        if (!$is_radio) {
            $files = @scandir($abs_dir);
            if ($files) {
                foreach ($files as $f) {
                    if ($f !== '.' && $f !== '..') {
                        $ext = strtolower(pathinfo($f, PATHINFO_EXTENSION));
                        if (in_array($ext, ['jpg', 'jpeg', 'png', 'gif'])) return '/coverart.php/' . $encoded_dir . '/' . rawurlencode($f);
                    }
                }
            }
        }
    }
    return '';
}

try {
    if ($action === 'sys_control') {
        $cmd = $_GET['cmd'] ?? '';
        if ($cmd === 'camilladsp_on') { exec('sudo -n systemctl start camilladsp'); echo json_encode(['success' => true, 'state' => 'on']); } 
        else if ($cmd === 'camilladsp_off') { exec('sudo -n systemctl stop camilladsp'); echo json_encode(['success' => true, 'state' => 'off']); } 
        else if ($cmd === 'camilladsp_status') { $status = trim(exec('sudo -n systemctl is-active camilladsp')); echo json_encode(['success' => true, 'active' => ($status === 'active')]); }
        else { echo json_encode(['success' => false, 'error' => 'Comando sconosciuto']); }
        exit;
    }

    else if ($action === 'sys_optimize') {
        $mode = $_GET['mode'] ?? 'startup';
        if ($mode === 'startup') { exec('pkill -f radiocover_plus.py'); echo json_encode(['success' => true, 'message' => 'Ottimizzazione completata']); } 
        else if ($mode === 'shutdown') { exec('rm -f ' . HIFI_CACHE_DIR . '/py_*.txt'); echo json_encode(['success' => true, 'message' => 'Servizi ripristinati']); }
        exit;
    }

    else if ($action === 'get_default_settings') {
        clearstatcache();
        if (file_exists(HIFI_DEFAULT_SETTINGS)) {
            $settings = json_decode(file_get_contents(HIFI_DEFAULT_SETTINGS), true);
            if ($settings !== null) { ob_clean(); echo json_encode($settings); exit; }
        }
        ob_clean(); echo json_encode([]); exit;
    }

    else if ($action === 'set_default_settings') {
        $json = file_get_contents('php://input'); $data = json_decode($json, true);
        if ($data !== null) {
            if (!is_dir(HIFI_CACHE_DIR)) @mkdir(HIFI_CACHE_DIR, 0775, true);
            if (file_put_contents(HIFI_DEFAULT_SETTINGS, json_encode($data, JSON_PRETTY_PRINT))) { echo json_encode(['success' => true]); exit; } 
            else { echo json_encode(['success' => false, 'error' => 'Impossibile scrivere il file.']); exit; }
        } else { echo json_encode(['success' => false, 'error' => 'Payload JSON non valido.']); exit; }
    }

    else if ($action === 'save_client_settings') {
        $json = file_get_contents('php://input'); $data = json_decode($json, true);
        if ($data !== null) {
            if (!is_dir(HIFI_CACHE_DIR)) @mkdir(HIFI_CACHE_DIR, 0775, true);
            $client_ip = $_SERVER['REMOTE_ADDR'];
            $file = HIFI_CACHE_DIR . '/client_' . md5($client_ip) . '.json';
            if (file_put_contents($file, json_encode($data, JSON_PRETTY_PRINT))) { echo json_encode(['success' => true]); } 
            else { echo json_encode(['success' => false, 'error' => 'Impossibile scrivere.']); }
        } else { echo json_encode(['success' => false, 'error' => 'Payload non valido.']); }
        exit;
    }

    else if ($action === 'get_client_settings') {
        $client_ip = $_SERVER['REMOTE_ADDR'];
        $file = HIFI_CACHE_DIR . '/client_' . md5($client_ip) . '.json';
        if (file_exists($file)) echo file_get_contents($file);
        else echo json_encode(['success' => false, 'error' => 'Not found']);
        exit;
    }

    else if ($action === 'delete_client_settings') {
        $client_ip = $_SERVER['REMOTE_ADDR'];
        $file = HIFI_CACHE_DIR . '/client_' . md5($client_ip) . '.json';
        if (file_exists($file)) @unlink($file);
        echo json_encode(['success' => true]); exit;
    }

    // --- STATUS PRINCIPALE NOW PLAYING ---
    else if ($action === 'status') {
        $moode_meta = [];
        if (file_exists('/var/local/www/currentsong.txt')) {
            $lines = @file('/var/local/www/currentsong.txt', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
            if ($lines) {
                foreach($lines as $line) {
                    $parts = explode('=', $line, 2);
                    if(count($parts) === 2) $moode_meta[trim($parts[0])] = trim($parts[1]);
                }
            }
        }

        $moode_player = $moode_meta['player'] ?? 'mpd';
        $squeeze_process = trim((string)@shell_exec('pgrep -f "[s]queezelite" 2>/dev/null')) !== '';
        $is_squeeze_source = in_array(strtoupper($moode_player), ['SQM', 'SQUEEZELITE'], true) || $squeeze_process;

        if ($is_squeeze_source) {
            $lms = get_lms_now_playing('Moodeaudio');
            if ($lms) {
                $lf = $lms['fields'];
                $mode = strtolower($lf['mode'] ?? 'stop');
                $state = in_array($mode, ['play', 'pause', 'stop'], true) ? $mode : 'stop';
                $title = $lf['playlist title'] ?? $lf['title'] ?? ($moode_meta['title'] ?? '');
                $artist = $lf['playlist artist'] ?? $lf['artist'] ?? ($moode_meta['artist'] ?? '');
                $album = $lf['playlist album'] ?? $lf['album'] ?? ($moode_meta['album'] ?? '');
                $track_id = $lf['playlist track_id'] ?? $lf['track_id'] ?? '';
                $cover_id = $lf['coverid'] ?? $lf['playlist coverid'] ?? $track_id;
                $cover = $lf['artwork_url'] ?? '';
                $moode_host = preg_replace('/:\d+$/', '', $_SERVER['HTTP_HOST'] ?? '127.0.0.1');
                $lms_base = 'http://' . $moode_host . ':9000';
                if ($cover !== '' && strpos($cover, '/') === 0) $cover = $lms_base . $cover;
                if ($cover !== '' && preg_match('~^https?://(127\.0\.0\.1|localhost)(:\d+)?/~i', $cover)) {
                    $cover = preg_replace('~^https?://(127\.0\.0\.1|localhost)(:\d+)?~i', $lms_base, $cover);
                }
                if ($cover === '' && $cover_id !== '') $cover = $lms_base . '/music/' . rawurlencode($cover_id) . '/cover.jpg';
                $url = $lf['playlist url'] ?? $lf['url'] ?? 'squeezelite://stream';
                [$dac_format, $dac_rate] = get_alsa_dac_info();
                $bitrate = $lf['bitrate'] ?? '';
                $audio_format = $lf['type'] ?? $lf['format'] ?? $bitrate;
                $raw_info = $lf;
                $raw_info['album'] = $album;
                $raw_info['genre'] = $lf['playlist genre'] ?? $lf['genre'] ?? '';
                $raw_info['year'] = $lf['playlist year'] ?? $lf['year'] ?? '';
                $raw_info['tracknum'] = $lf['playlist tracknum'] ?? $lf['tracknum'] ?? '';
                $raw_info['disc'] = $lf['playlist disc'] ?? $lf['disc'] ?? '';
                $raw_info['bitrate'] = $bitrate;
                $raw_info['player_name'] = $lms['player']['name'] ?? 'Moodeaudio';
                $raw_info['player_id'] = $lms['player']['playerid'] ?? '';
                echo json_encode([
                    'state' => $state, 'active_source' => 'SQUEEZELITE',
                    'volume' => isset($lf['mixer volume']) ? (int)round((float)$lf['mixer volume']) : (int)($lf['volume'] ?? 0),
                    'elapsed' => (float)($lf['time'] ?? 0), 'duration' => (float)($lf['duration'] ?? 0),
                    'title' => $title, 'artist' => $artist, 'file' => $url, 'coverUrl' => $cover,
                    'audio_format' => $audio_format,
                    'repeat' => (string)($lf['playlist repeat'] ?? $lf['repeat'] ?? '0'),
                    'random' => (string)($lf['playlist shuffle'] ?? $lf['shuffle'] ?? '0'),
                    'is_bluetooth' => false, 'moode_meta' => $moode_meta,
                    'dac_format' => $dac_format, 'dac_rate' => $dac_rate, 'raw_info' => $raw_info
                ], JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
                exit;
            }
        }

        if (!$socket) {
            $socket = @fsockopen('127.0.0.1', 6600, $errno, $errstr, 1);
            if ($socket) fgets($socket);
        }
        if (!$socket) {
            [$dac_format, $dac_rate] = get_alsa_dac_info();
            echo json_encode(['state' => 'stop', 'active_source' => ($is_squeeze_source ? 'SQUEEZELITE' : 'MPD'), 'volume' => 0, 'elapsed' => 0, 'duration' => 0, 'title' => '', 'artist' => '', 'file' => '', 'coverUrl' => '', 'audio_format' => '', 'repeat' => '0', 'random' => '0', 'is_bluetooth' => false, 'moode_meta' => $moode_meta, 'dac_format' => $dac_format, 'dac_rate' => $dac_rate, 'raw_info' => []]);
            exit;
        }
        $status_raw = send_mpd_command($socket, 'status');
        $song_raw = send_mpd_command($socket, 'currentsong');

        $status = [];
        foreach (explode("\n", $status_raw) as $line) {
            if (strpos($line, ':') !== false) {
                $parts = explode(':', $line, 2);
                if (count($parts) === 2) $status[trim($parts[0])] = trim($parts[1]);
            }
        }

        $song = [];
        foreach (explode("\n", $song_raw) as $line) {
            if (strpos($line, ':') !== false) {
                $parts = explode(':', $line, 2);
                if (count($parts) === 2) $song[strtolower(trim($parts[0]))] = trim($parts[1]);
            }
        }

        $file = $song['file'] ?? '';
        $title_tag = $song['title'] ?? '';
        $station_tag = $song['name'] ?? '';
        $final_title = $title_tag;
        $final_artist = $song['artist'] ?? '';

        $moode_file = $moode_meta['file'] ?? '';
        $moode_player = $moode_meta['player'] ?? 'mpd';

        $active_source = 'MPD';
        $upper_player = strtoupper($moode_player);
        
        $source_map = [
            'BLUEZ' => 'BLUETOOTH',
            'LIBRESPOT' => 'SPOTIFY',
            'SHAIRPORT-SYNC' => 'AIRPLAY',
            'SQM' => 'SQUEEZELITE',
            'ROON' => 'ROON'
        ];
        
        if (isset($source_map[$upper_player])) {
            $active_source = $source_map[$upper_player];
        } elseif ($upper_player !== 'MPD') {
            $active_source = $upper_player;
        }

        $is_hw_playing = false;
        $hw_files = glob('/proc/asound/card*/pcm*p/sub0/hw_params');
        if (is_array($hw_files)) {
            foreach ($hw_files as $file_hw) {
                $content = @file_get_contents($file_hw);
                if ($content && strpos($content, 'format:') !== false && strpos($content, 'closed') === false) {
                    $is_hw_playing = true;
                    break;
                }
            }
        }

        $current_state = $status['state'] ?? 'stop';

        // --- RILEVAMENTO REALE DELLA CONNESSIONE BLUETOOTH (ZERO LAG) ---
        $is_bt_connected = false;
        
        // Metodo 1: Interroga il demone Bluetooth nativo tramite bluetoothctl
        $bt_devices = @shell_exec('timeout 0.5 sudo -n bluetoothctl devices Connected 2>/dev/null');
        if (!empty($bt_devices) && stripos($bt_devices, 'Device') !== false) {
            $is_bt_connected = true;
        }
        
        // Metodo 2: Fallback di sicurezza con hcitool
        if (!$is_bt_connected) {
            $hci_out = @shell_exec('hcitool con 2>/dev/null');
            if (!empty($hci_out) && stripos($hci_out, 'handle') !== false) {
                $is_bt_connected = true;
            }
        }

        // --- LOGICA ANTI SPIN-DOWN E RICONOSCIMENTO SORGENTI ESTERNE ---
        if ($is_hw_playing) {
            // CASO 1: L'hardware sta emettendo suono
            if ($current_state !== 'play') {
                // MPD è in Stop/Pausa, quindi la musica arriva da una sorgente esterna
                $current_state = 'play';
                
                if ($active_source === 'MPD') {
                    if ($is_bt_connected) {
                        $active_source = 'BLUETOOTH';
                    } else {
                        // Cerca altri demoni (Spotify, Airplay) solo se l'audio sta suonando
                        $ps_list = @shell_exec('pgrep -l -i "librespot|spotify|shairport|squeezelite|sqm|roon|raat"');
                        if (stripos($ps_list, 'librespot') !== false || stripos($ps_list, 'spotify') !== false) {
                            $active_source = 'SPOTIFY';
                        } elseif (stripos($ps_list, 'shairport') !== false) {
                            $active_source = 'AIRPLAY';
                        } elseif (stripos($ps_list, 'squeezelite') !== false || stripos($ps_list, 'sqm') !== false) {
                            $active_source = 'SQUEEZELITE';
                        } elseif (stripos($ps_list, 'raat') !== false || stripos($ps_list, 'roon') !== false) {
                            $active_source = 'ROON';
                        }
                    }
                }
                
                $final_title = $moode_meta['title'] ?? '';
                $final_artist = $moode_meta['artist'] ?? $active_source;
                
                // Fallback estremo per tentare di estrarre i metadati Bluetooth forzatamente dal sistema
                if ($active_source === 'BLUETOOTH' && empty(trim($final_title))) {
                    $bt_meta = @shell_exec('playerctl -p bluez metadata --format "{{title}}|||{{artist}}" 2>/dev/null');
                    if (!empty(trim($bt_meta))) {
                        $meta_parts = explode('|||', trim($bt_meta));
                        if (!empty(trim($meta_parts[0]))) {
                            $final_title = trim($meta_parts[0]);
                            $final_artist = trim($meta_parts[1] ?? 'Bluetooth');
                        }
                    }
                }
                
                $file = strtolower($active_source) . '://stream';

            } else {
                // MPD sta suonando nativamente (Libreria, Web Radio, ecc.)
                $active_source = 'MPD';
                if (empty($final_title)) $final_title = $moode_meta['title'] ?? '';
                if (empty($final_artist)) $final_artist = $moode_meta['artist'] ?? '';
                if (empty($file)) $file = !empty($moode_file) ? $moode_file : '';
            }
        } else {
            // CASO 2: L'hardware è silenzioso (Silenzio o Stop)
            if ($is_bt_connected) {
                // Il telefono è fisicamente connesso, ma la musica è in pausa. (Mantiene il logo!)
                $current_state = 'stop'; // <-- VU Meter fermi
                $active_source = 'BLUETOOTH';
                $final_title = ''; 
                $final_artist = 'Dispositivo Connesso';
                $file = 'bluetooth://stream';
            } else {
                // Nessuna connessione attiva. Ripristina lo stato nativo di MPD.
                $active_source = 'MPD';
                if (empty($final_title)) $final_title = $moode_meta['title'] ?? '';
                if (empty($final_artist)) $final_artist = $moode_meta['artist'] ?? '';
                if (empty($file)) $file = !empty($moode_file) ? $moode_file : '';
            }
        }

        $file_upper = strtoupper($file);
        $is_webradio = (
            strpos($file, 'http://') === 0 || 
            strpos($file, 'https://') === 0 || 
            strpos($file_upper, 'RADIO/') === 0 || 
            strpos($file_upper, 'WEBRADIO/') === 0 ||
            substr($file_upper, -4) === '.M3U' ||
            substr($file_upper, -4) === '.PLS' ||
            substr($file_upper, -5) === '.M3U8'
        );

        $is_bluetooth = ($active_source === 'BLUETOOTH' || stripos($file_upper, 'BLUETOOTH') !== false);
        $coverUrl = $file ? get_cached_cover_url($file) : '';
		
		        // --- METADATI BLUETOOTH DA MOODE ---
        $bt_sformat = '';
        $bt_oformat = '';

        if ($is_bluetooth) {
            $btmeta_file = '/var/local/www/btmeta.json';
            if (is_readable($btmeta_file)) {
                $btmeta = json_decode(@file_get_contents($btmeta_file), true);

                if (is_array($btmeta)) {
                    if (!empty($btmeta['title'])) $final_title = $btmeta['title'];
                    if (!empty($btmeta['artist'])) $final_artist = $btmeta['artist'];
                    if (!empty($btmeta['album'])) $moode_meta['album'] = $btmeta['album'];
                    if (!empty($btmeta['cover_url'])) $coverUrl = $btmeta['cover_url'];

                    $bt_sformat = $btmeta['sformat'] ?? '';
                    $bt_oformat = $btmeta['oformat'] ?? '';

                    if (!empty($btmeta['duration'])) {
                        $status['duration'] = intval($btmeta['duration']) / 1000;
                    }
                }
            }
        }

        // Routine dedicata alle Web Radio
        if ($is_webradio && !$is_bluetooth) {
            $found_cover = false;
            if (!empty($title_tag) || !empty($station_tag)) {
                $current_track_hash = md5($station_tag . '_' . $title_tag);
                $python_cache_file = HIFI_CACHE_DIR . '/py_' . $current_track_hash . '.txt';

                if (file_exists($python_cache_file)) {
                    $cached_url = trim(@file_get_contents($python_cache_file));
                    if (!empty($cached_url) && strpos($cached_url, 'http') === 0) {
                        $coverUrl = $cached_url; $found_cover = true;
                    }
                } else {
                    $cmd_title = escapeshellarg($title_tag ?: 'Unknown');
                    $cmd_station = escapeshellarg($station_tag ?: 'Unknown');
                    $py_script_path = '/var/www/util/radiocover_plus.py';
                    if (file_exists($py_script_path)) {
                        @file_put_contents($python_cache_file, 'LOADING');
                        $bg_cmd = "/usr/bin/python3 $py_script_path --title $cmd_title --station $cmd_station > " . escapeshellarg($python_cache_file) . " 2>/dev/null &";
                        exec($bg_cmd);
                    }
                }
            }
            if (!$found_cover && !empty($file)) {
                $db = get_moode_db();
                if ($db) {
                    $stmt = $db->prepare("SELECT name FROM cfg_radio WHERE station = :url LIMIT 1");
                    $stmt->bindValue(':url', $file);
                    $res = $stmt->execute();
                    if ($row = $res->fetchArray(SQLITE3_ASSOC)) {
                        $db_name = $row['name'];
                        $logo_paths = [ '/var/local/www/imagesw/radio-logos/thumbs/' . $db_name . '.jpg', '/var/local/www/imagesw/radio-logos/' . $db_name . '.jpg', '/var/local/www/imagesw/rb-logos/thumbs/' . $db_name . '.jpg', '/var/local/www/imagesw/rb-logos/' . $db_name . '.jpg', '/var/local/www/imagesw/rb-logos/' . $db_name . '.png' ];
                        foreach ($logo_paths as $p) {
                            if (@file_exists($p)) {
                                $coverUrl = str_replace('/var/local/www', '', $p);
                                $parts = explode('/', $coverUrl); $parts[count($parts)-1] = rawurlencode($parts[count($parts)-1]);
                                $coverUrl = implode('/', $parts); $found_cover = true; break;
                            }
                        }
                    }
                    $db->close();
                }
            }
            if (!$found_cover) {
                $recent_file = '/var/local/www/rb-cache/recently_played.json';
                $logo_name = '';
                if (file_exists($recent_file)) {
                    $radios = json_decode(@file_get_contents($recent_file), true);
                    if (is_array($radios)) {
                        foreach ($radios as $radio) {
                            if (!empty($radio['url']) && (strpos($file, $radio['url']) !== false || strpos($radio['url'], $file) !== false)) {
                                if (!empty($radio['favicon'])) { $coverUrl = $radio['favicon']; $found_cover = true; }
                                $logo_name = $radio['name']; break;
                            }
                        }
                    }
                }
                if (!$found_cover && !empty($logo_name)) {
                    $paths = [ '/var/local/www/imagesw/rb-logos/thumbs/' . $logo_name . '.jpg', '/var/local/www/imagesw/rb-logos/' . $logo_name . '.jpg' ];
                    foreach ($paths as $p) {
                        if (@file_exists($p)) {
                            $coverUrl = str_replace('/var/local/www', '', $p);
                            $parts = explode('/', $coverUrl); $parts[count($parts)-1] = rawurlencode($parts[count($parts)-1]);
                            $coverUrl = implode('/', $parts); $found_cover = true; break;
                        }
                    }
                }
            }
            if (!$found_cover && !empty($station_tag)) {
                $search_name = strtolower(trim($station_tag));
                $thumb_dirs = [ '/var/local/www/imagesw/rb-logos/thumbs/', '/var/local/www/imagesw/rb-logos/', '/var/local/www/imagesw/radio-logos/thumbs/', '/var/local/www/imagesw/radio-logos/' ];
                foreach ($thumb_dirs as $dir) {
                    if ($found_cover) break;
                    if (is_dir($dir)) {
                        $files = scandir($dir);
                        foreach ($files as $f) {
                            if ($f !== '.' && $f !== '..') {
                                $f_clean = strtolower(pathinfo($f, PATHINFO_FILENAME));
                                if (strpos($search_name, $f_clean) !== false || strpos($f_clean, $search_name) !== false) {
                                    $rel_dir = str_replace('/var/local/www', '', $dir);
                                    $coverUrl = $rel_dir . rawurlencode($f); $found_cover = true; break;
                                }
                            }
                        }
                    }
                }
            }
            if (!$found_cover) { $coverUrl = ''; }
        }

        $dac_format = '';
        $dac_rate = '';
        if (is_array($hw_files)) {
            foreach ($hw_files as $file_hw) {
                $content = @file_get_contents($file_hw);
                if ($content && preg_match('/^format:\s*(\w+)/m', $content, $m)) {
                    $dac_format = $m[1];
                    if (preg_match('/^rate:\s*(\d+)/m', $content, $m_rate)) $dac_rate = $m_rate[1];
                    break;
                }
            }
        }
        
        if (empty($dac_format) && isset($status['audio'])) {
            $parts = explode(':', $status['audio']);
            if (count($parts) >= 2) {
                $dac_rate = $parts[0];
                $dac_format = (strpos($status['audio'], 'dsd') !== false) ? 'DSD' : $parts[1] . ' (DSP)';
            }
        }

        $response = [
            'state' => $current_state,
            'active_source' => $active_source,
            'volume' => isset($status['volume']) ? (int)$status['volume'] : 0,
            'elapsed' => isset($status['elapsed']) ? (float)$status['elapsed'] : 0,
            'duration' => isset($status['duration']) ? (float)$status['duration'] : (isset($song['duration']) ? (float)$song['duration'] : 0),
            'title' => $final_title,
            'artist' => $final_artist,
            'file' => $file,
            'coverUrl' => $coverUrl,
            'audio_format' => $status['audio'] ?? '',
			'bt_source_format' => $bt_sformat,
            'bt_output_format' => $bt_oformat,
            'repeat' => $status['repeat'] ?? '0',
            'random' => $status['random'] ?? '0',
            'is_bluetooth' => $is_bluetooth,
            'moode_meta' => $moode_meta,
            'dac_format' => $dac_format,
            'dac_rate' => $dac_rate,
            'raw_info' => array_merge($status, $song)
        ];

        echo json_encode($response);
    }

    // --- RECUPERO LIBRERIE (Radio, Coda, Album, Ecc) ---
    else if ($action === 'radios') {
        $radios = [];
        $folders = ['RADIO', 'WEBRADIO'];
        foreach ($folders as $folder) {
            $ls_raw = send_mpd_command($socket, 'lsinfo "' . $folder . '"');
            $current_item = [];
            foreach (explode("\n", $ls_raw) as $line) {
                if (strpos($line, ': ') !== false) {
                    $parts = explode(': ', $line, 2);
                    if (count($parts) === 2) {
                        $k = strtolower(trim($parts[0]));
                        $v = trim($parts[1]);
                        if ($k === 'file' || $k === 'playlist') {
                            if (!empty($current_item)) $radios[] = $current_item;
                            $cover = get_cached_cover_url($v);
                            $current_item = [ 'type' => 'radio', 'file' => $v, 'name' => basename($v), 'coverUrl' => $cover, 'genre' => 'Cartella ' . $folder, 'country' => '' ];
                        } else if ($k === 'title' && !empty($current_item)) {
                            $current_item['name'] = $v;
                        }
                    }
                }
            }
            if (!empty($current_item)) $radios[] = $current_item;
        }
        echo json_encode($radios);
    }
    else if ($action === 'radio_recent') {
        $recent_file = '/var/local/www/rb-cache/recently_played.json';
        if (file_exists($recent_file)) {
            $json_data = @file_get_contents($recent_file);
            $radios = json_decode($json_data, true);
            $results = [];
            if (is_array($radios)) {
                foreach ($radios as $radio) {
                    $results[] = [ 'type' => 'radio_browser', 'name' => $radio['name'] ?? 'Sconosciuta', 'file' => $radio['url'] ?? '', 'coverUrl' => !empty($radio['favicon']) ? $radio['favicon'] : '/imagesw/rb-logos/thumbs/' . rawurlencode($radio['name']) . '.jpg', 'genre' => $radio['tags'] ?? '', 'country' => $radio['country'] ?? '' ];
                }
            }
            echo json_encode($results);
        } else { echo json_encode([]); }
    }
    else if ($action === 'queue') {
		    if (is_squeezelite_active()) {
            $lms = get_lms_now_playing('Moodeaudio');
            $player_id = $lms['player']['playerid'] ?? '';

            if ($player_id === '') {
                echo json_encode([]);
                exit;
            }

            $status_raw = lms_cli_command($player_id . ' status 0 100 tags:abcdefghijklmopqrstuvwxyz');
            $fields = parse_lms_cli_fields($status_raw);

            $current_index = isset($fields['playlist_cur_index'])
                ? intval($fields['playlist_cur_index']) : -1;

            $queue = [];
            $track = [];

            preg_match_all('/playlist%20index%3A\d+.*?(?=playlist%20index%3A\d+|$)/', $status_raw, $matches);

            foreach ($matches[0] as $entry) {
                $item = parse_lms_cli_fields($entry);

                if (empty($item['id'])) continue;

                $index = intval($item['playlist index'] ?? -1);

                $queue[] = [
                    'id' => $item['id'],
                    'title' => $item['title'] ?? 'Sconosciuto',
                    'artist' => $item['artist'] ?? '',
                    'file' => $item['url'] ?? '',
                    'duration' => floatval($item['duration'] ?? 0),
                    'current' => ($index === $current_index)
                ];
            }

            echo json_encode($queue);
            exit;
        }
        $playlist_raw = send_mpd_command($socket, 'playlistinfo');
        $status_raw = send_mpd_command($socket, 'status');
        $status = [];
        foreach (explode("\n", $status_raw) as $line) {
            if (strpos($line, 'songid:') === 0) $status['songid'] = trim(substr($line, 7));
        }
        $current_songid = $status['songid'] ?? -1;
        $queue = []; $current_song = [];
        foreach (explode("\n", $playlist_raw) as $line) {
            if (strpos($line, ':') !== false) {
                $parts = explode(':', $line, 2);
                if (count($parts) === 2) {
                    $k = strtolower(trim($parts[0])); $v = trim($parts[1]);
                    if ($k === 'file') {
                        if (!empty($current_song)) $queue[] = $current_song;
                        $current_song = ['file' => $v, 'title' => basename($v), 'artist' => '', 'duration' => 0, 'id' => '0', 'current' => false];
                    }
                    if ($k === 'title') $current_song['title'] = $v;
                    if ($k === 'artist') $current_song['artist'] = $v;
                    if ($k === 'duration') $current_song['duration'] = (float)$v;
                    if ($k === 'id') $current_song['id'] = $v;
                }
            }
        }
        if (!empty($current_song)) $queue[] = $current_song;
        foreach ($queue as &$item) { $item['current'] = ($item['id'] === $current_songid); }
        echo json_encode($queue);
    }
    else if ($action === 'playlists') {
        $raw = send_mpd_command($socket, 'listplaylists'); $res = [];
        foreach (explode("\n", $raw) as $line) { if (strpos($line, 'playlist: ') === 0) $res[] = trim(substr($line, 10)); }
        echo json_encode($res);
    }
    else if ($action === 'browse') {
        $uri = $_GET['uri'] ?? '';
        $mpd_cmd = $uri ? 'lsinfo "' . str_replace('"', '\"', $uri) . '"' : 'lsinfo';
        $ls_raw = send_mpd_command($socket, $mpd_cmd);
        $res = []; $current_item = [];
        foreach (explode("\n", $ls_raw) as $line) {
            if (strpos($line, ': ') !== false) {
                $parts = explode(': ', $line, 2);
                if (count($parts) === 2) {
                    $k = strtolower(trim($parts[0])); $v = trim($parts[1]);
                    if ($k === 'directory' || $k === 'file' || $k === 'playlist') {
                        if (!empty($current_item)) $res[] = $current_item;
                        $cover = ($k === 'file' || $k === 'playlist') ? get_cached_cover_url($v) : '';
                        $current_item = ['type' => $k, 'path' => $v, 'name' => basename($v), 'coverUrl' => $cover];
                    } else if ($k === 'title' && !empty($current_item)) { $current_item['title'] = $v; }
                }
            }
        }
        if (!empty($current_item)) $res[] = $current_item;
        echo json_encode($res);
    }
    else if ($action === 'folder_cover') {
        $folder = str_replace('"', '\"', $_GET['folder'] ?? '');
        $coverUrl = get_cached_cover_url($folder . '/dummy.ext');
        if (strpos($coverUrl, 'dummy.ext') !== false) $coverUrl = '';
        echo json_encode(['coverUrl' => $coverUrl]);
    }
    else if ($action === 'artists') {
        $items = get_cached_data('all_artists', 86400, function() use ($socket) {
            $raw = send_mpd_command($socket, 'list artist'); $res = [];
            foreach (explode("\n", $raw) as $line) { if (strpos($line, 'Artist: ') === 0) $res[] = trim(substr($line, 8)); }
            return array_values(array_filter($res));
        });
        echo json_encode($items);
    }
    else if ($action === 'artist_albums') {
        $artist = str_replace('"', '\"', $_GET['artist'] ?? '');
        $items = get_cached_data('albums_of_' . md5($artist), 86400, function() use ($socket, $artist) {
            $raw = send_mpd_command($socket, 'list album artist "' . $artist . '"'); $res = [];
            foreach (explode("\n", $raw) as $line) { if (strpos($line, 'Album: ') === 0) $res[] = trim(substr($line, 7)); }
            return array_values(array_filter($res));
        });
        echo json_encode($items);
    }
    else if ($action === 'albums') {
        $items = get_cached_data('all_albums', 86400, function() use ($socket) {
            $raw = send_mpd_command($socket, 'list album'); $res = [];
            foreach (explode("\n", $raw) as $line) { if (strpos($line, 'Album: ') === 0) $res[] = trim(substr($line, 7)); }
            return array_values(array_filter($res));
        });
        echo json_encode($items);
    }
    else if ($action === 'album_tracks') {
        $album = str_replace('"', '\"', $_GET['album'] ?? '');
        $results = get_cached_data('tracks_of_' . md5($album), 86400, function() use ($socket, $album) {
            $raw = send_mpd_command($socket, 'find album "' . $album . '"'); $res = []; $current = [];
            foreach (explode("\n", $raw) as $line) {
                if (strpos($line, ':') !== false) {
                    $parts = explode(':', $line, 2);
                    if (count($parts) === 2) {
                        $k = strtolower(trim($parts[0])); $v = trim($parts[1]);
                        if ($k === 'file') {
                            if (!empty($current)) $res[] = $current;
                            $coverUrl = get_cached_cover_url($v);
                            $current = ['file' => $v, 'title' => basename($v), 'artist' => '', 'track' => '', 'coverUrl' => $coverUrl];
                        }
                        if ($k === 'title') $current['title'] = $v;
                        if ($k === 'artist') $current['artist'] = $v;
                        if ($k === 'track') $current['track'] = $v;
                    }
                }
            }
            if (!empty($current)) $res[] = $current;
            return $res;
        });
        echo json_encode($results);
    }
    else if ($action === 'album_cover' || $action === 'artist_cover') {
        $type = $action === 'album_cover' ? 'album' : 'artist';
        $val = str_replace('"', '\"', $_GET[$type] ?? '');
        $cover_data = get_cached_data("cover_path_{$type}_" . md5($val), 86400, function() use ($socket, $type, $val) {
            $raw = send_mpd_command($socket, "find $type \"$val\""); $coverUrl = '';
            foreach (explode("\n", $raw) as $line) {
                if (stripos($line, 'file: ') === 0) { $coverUrl = get_cached_cover_url(trim(substr($line, 6))); break; }
            }
            return ['coverUrl' => $coverUrl];
        });
        echo json_encode($cover_data);
    }
    else if ($action === 'search') {
        $raw_query = trim($_GET['q'] ?? ''); $lang = $_GET['lang'] ?? 'it'; $search_term = strtolower($raw_query);
        $detected_type = 'any';
        $intents = [ 'album' => ['album '], 'artist' => ['artista ', 'cantante ', 'gruppo '], 'title' => ['brano ', 'canzone ', 'traccia '], 'playlist' => ['playlist '], 'genre' => ['genere ', 'tipo '] ];
        foreach ($intents as $type => $keywords) {
            foreach ($keywords as $kw) {
                if (strpos($search_term, $kw) !== false) { $detected_type = $type; $search_term = str_replace($kw, '', $search_term); break 2; }
            }
        }
        $stop_words = ['metti', 'riproduci', 'suona', 'ascolta', 'il', 'lo', 'la', 'i', 'gli', 'le', 'un', 'uno', 'una', 'di', 'del', 'della', 'per', 'favore'];
        $clean_words = array_filter(explode(' ', $search_term), function($w) use ($stop_words) { return !in_array($w, $stop_words) && strlen($w) > 1; });
        $final_query = empty($clean_words) ? trim($search_term) : implode(' ', $clean_words);
        $safe_q = str_replace('"', '\"', $final_query);
        $search_type = $_GET['type'] ?? $detected_type;
        $mpd_search_type = in_array($search_type, ['album', 'artist', 'title']) ? $search_type : 'any';
        $raw = send_mpd_command($socket, "search $mpd_search_type \"$safe_q\"");
        $results = []; $current = []; $seen_albums = []; $seen_artists = [];
        
        $process_item = function($item) use (&$results, &$seen_albums, &$seen_artists, $search_type, $final_query) {
            if (empty($item['file'])) return;
            if ($search_type === 'album') {
                if (!empty($item['album']) && stripos($item['album'], $final_query) !== false) {
                    $artist_tag = $item['albumartist'] ?? $item['artist'] ?? '';
                    $alb_key = md5(strtolower(trim($item['album'])) . '_' . strtolower(trim($artist_tag)));
                    if (!isset($seen_albums[$alb_key])) { $seen_albums[$alb_key] = true; $results[] = ['type' => 'album', 'name' => $item['album'], 'artist' => $artist_tag, 'coverUrl' => get_cached_cover_url($item['file'])]; }
                }
            } else if ($search_type === 'artist') {
                if (!empty($item['artist']) && stripos($item['artist'], $final_query) !== false) {
                    $art_key = strtolower(trim($item['artist']));
                    if (!isset($seen_artists[$art_key])) { $seen_artists[$art_key] = true; $results[] = ['type' => 'artist', 'name' => $item['artist'], 'coverUrl' => get_cached_cover_url($item['file'])]; }
                }
            } else {
                $match = false;
                if ($search_type === 'any' || $search_type === 'radio') $match = true;
                else if ($search_type === 'title' && stripos($item['title'] ?? '', $final_query) !== false) $match = true;
                else if ($search_type === 'genre' && stripos($item['genre'] ?? '', $final_query) !== false) $match = true;
                else if ($search_type === 'file' && stripos($item['file'] ?? '', $final_query) !== false) $match = true;
                if ($match) { $results[] = ['type' => 'file', 'file' => $item['file'], 'title' => $item['title'] ?? basename($item['file']), 'artist' => $item['artist'] ?? '', 'album' => $item['album'] ?? '', 'coverUrl' => get_cached_cover_url($item['file'])]; }
            }
        };

        foreach (explode("\n", $raw) as $line) {
            if (strpos($line, ':') !== false) {
                $parts = explode(':', $line, 2);
                if (count($parts) === 2) {
                    $k = strtolower(trim($parts[0])); $v = trim($parts[1]);
                    if ($k === 'file') {
                        if (!empty($current)) $process_item($current);
                        $current = ['file' => $v, 'title' => '', 'artist' => '', 'album' => '', 'albumartist' => '', 'genre' => ''];
                    } else if (in_array($k, ['title', 'artist', 'album', 'albumartist', 'genre'])) { $current[$k] = $v; }
                }
            }
        }
        if (!empty($current)) $process_item($current);

        $final_results = array_values($results);

        if (isset($_GET['autoplay']) && $_GET['autoplay'] === 'true') {
            send_mpd_command($socket, 'clear'); 
            if (!empty($final_results)) {
                $best = $final_results[0];
                if ($search_type === 'playlist') send_mpd_command($socket, 'load "' . str_replace('"', '\"', $safe_q) . '"');
                else if ($search_type === 'album') send_mpd_command($socket, 'findadd album "' . str_replace('"', '\"', $best['name']) . '"');
                else if ($search_type === 'artist') send_mpd_command($socket, 'findadd artist "' . str_replace('"', '\"', $best['name']) . '"');
                else send_mpd_command($socket, 'searchadd ' . $mpd_search_type . ' "' . str_replace('"', '\"', $safe_q) . '"');
            }
            send_mpd_command($socket, 'play');
            echo json_encode(['success' => true, 'played' => ['intent' => $search_type, 'query' => $final_query]]);
            exit;
        }
        echo json_encode($final_results);
    }

    else if ($action === 'command') { 
        $cmd = $_GET['cmd'] ?? '';
        $param = $_GET['param'] ?? '';
        $mpd_cmd = '';

        if (is_squeezelite_active()) {
            $lms = get_lms_now_playing('Moodeaudio');
            $player_id = $lms['player']['playerid'] ?? '';

            if ($player_id === '') {
                echo json_encode(['success' => false, 'error' => 'Player LMS non trovato']);
                exit;
            }

            $lms_command = '';
            
			if ($cmd === 'playid') {
                $target_id = intval($param);
                $queue_raw = lms_cli_command($player_id . ' status 0 100 tags:abcdefghijklmopqrstuvwxyz');
                preg_match_all('/playlist%20index%3A(\d+).*?id%3A(\d+)/', $queue_raw, $matches, PREG_SET_ORDER);

                foreach ($matches as $match) {
                    if (intval($match[2]) === $target_id) {
                        $lms_command = 'playlist index ' . intval($match[1]);
                        break;
                    }
                }

                if ($lms_command === '') {
                    echo json_encode(['success' => false, 'error' => 'Brano non trovato nella coda LMS']);
                    exit;
                }
            }

            if ($cmd === 'volume') {
                $vol = max(0, min(100, intval($param)));
                $lms_command = 'mixer volume ' . $vol;
            }

            if ($cmd === 'play') $lms_command = 'play';
            else if ($cmd === 'pause') $lms_command = 'pause 1';
            else if ($cmd === 'stop') $lms_command = 'stop';
            else if ($cmd === 'next') $lms_command = 'playlist index +1';
            else if ($cmd === 'previous') $lms_command = 'playlist index -1';
            else if ($cmd === 'repeat') $lms_command = 'playlist repeat ' . (intval($param) ? '2' : '0');
            else if ($cmd === 'random') $lms_command = 'playlist shuffle ' . (intval($param) ? '1' : '0');

            if ($lms_command !== '') {
                $result = lms_cli_command($player_id . ' ' . $lms_command);
                echo json_encode(['success' => true, 'backend' => 'lms', 'response' => $result]);
                exit;
            }

            if (in_array($cmd, ['seek', 'playid', 'toggle'], true)) {
			   echo json_encode(['success' => false, 'error' => 'Comando non ancora gestito per LMS']);
                exit;
            }
        }

        
        // --- COMANDI FISICI BLUETOOTH AVRCP ---
        $bt_player = '';

        $moode_meta_file = '/var/local/www/currentsong.txt';
        if (is_readable($moode_meta_file)) {
            $moode_lines = @file($moode_meta_file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
            if ($moode_lines) {
                foreach ($moode_lines as $line) {
                    $parts = explode('=', $line, 2);
                    if (count($parts) === 2 && trim($parts[0]) === 'player') {
                        if (strtoupper(trim($parts[1])) === 'BLUEZ') {
                            $bt_player = 'BLUEZ';
                        }
                        break;
                    }
                }
            }
        }

        // Se BlueZ è la sorgente, invia i comandi al player AVRCP
        $bt_connected_now = trim((string)@shell_exec('bluetoothctl devices Connected 2>/dev/null')) !== '';

            $mpd_status = send_mpd_command($socket, 'status');
            $mpd_playing = preg_match('/^state: play$/m', $mpd_status) === 1;

            if (
                $bt_connected_now &&
                !$mpd_playing &&
                in_array($cmd, ['play', 'pause', 'stop', 'next', 'previous', 'repeat', 'random'], true)
            ) {
            $bt_tree = trim((string)@shell_exec('busctl --system tree org.bluez 2>/dev/null'));
            $bt_method = [
                'play'     => 'Play',
                'pause'    => 'Pause',
                'stop'     => 'Stop',
                'next'     => 'Next',
                'previous' => 'Previous'
            ][$cmd] ?? '';

            $bt_players = [];
            if (preg_match_all('~(/org/bluez/[^\\s]+/player\\d+)~', $bt_tree, $matches)) {
                $bt_players = array_unique($matches[1]);
            }

            foreach ($bt_players as $bt_path) {
                $bt_connected = trim((string)@shell_exec(
                    'busctl --system get-property org.bluez ' .
                    escapeshellarg(dirname($bt_path)) .
                    ' org.bluez.Device1 Connected 2>/dev/null'
                ));

                if ($bt_connected === 'b true') {
                    $bt_result = [];
                    $bt_exit = 0;
                    if ($cmd === 'repeat' || $cmd === 'random') {
                        $bt_property = ($cmd === 'repeat') ? 'Repeat' : 'Shuffle';
                        $bt_value = intval($param) ? 'alltracks' : 'off';

                        exec(
                            'busctl --system set-property org.bluez ' .
                            escapeshellarg($bt_path) .
                            ' org.bluez.MediaPlayer1 ' . $bt_property .
                            ' s ' . escapeshellarg($bt_value) . ' 2>&1',
                            $bt_result,
                            $bt_exit
                        );
                    } else {
                        exec(
                            'busctl --system call org.bluez ' .
                            escapeshellarg($bt_path) .
                            ' org.bluez.MediaPlayer1 ' . $bt_method . ' 2>&1',
                            $bt_result,
                            $bt_exit
                        );
                    }

                    if ($bt_exit === 0) {
                        echo json_encode(['success' => true, 'backend' => 'bluetooth']);
                    } else {
                        echo json_encode([
                            'success' => false,
                            'backend' => 'bluetooth',
                            'error' => implode("\n", $bt_result)
                        ]);
                    }
                    exit;
                }
            }

            echo json_encode(['success' => false, 'backend' => 'bluetooth', 'error' => 'Player Bluetooth non trovato o non connesso']);
            exit;
        }

		
		if ($cmd === 'toggle') {
            $status_raw = send_mpd_command($socket, 'status');
            $song_raw = send_mpd_command($socket, 'currentsong');
            $state = ''; $file = '';
            foreach (explode("\n", $status_raw) as $line) { if (strpos($line, 'state:') === 0) $state = trim(substr($line, 6)); }
            foreach (explode("\n", $song_raw) as $line) { if (stripos($line, 'file:') === 0) $file = trim(substr($line, 6)); }
            
            $is_webradio = (stripos($file, 'http://') === 0 || stripos($file, 'https://') === 0 || stripos($file, 'RADIO/') === 0 || stripos($file, 'WEBRADIO/') === 0);
            $mpd_cmd = ($state === 'play') ? ($is_webradio ? 'stop' : 'pause 1') : 'play';
        }
        else if ($cmd === 'play') $mpd_cmd = 'play';
        else if ($cmd === 'stop') $mpd_cmd = 'stop'; 
        else if ($cmd === 'pause') {
            $song_raw = send_mpd_command($socket, 'currentsong'); $file = '';
            foreach (explode("\n", $song_raw) as $line) { if (stripos($line, 'file:') === 0) $file = trim(substr($line, 6)); }
            $is_webradio = (stripos($file, 'http://') === 0 || stripos($file, 'https://') === 0 || stripos($file, 'RADIO/') === 0 || stripos($file, 'WEBRADIO/') === 0);
            $mpd_cmd = $is_webradio ? 'stop' : 'pause 1';
        }
        else if ($cmd === 'next') $mpd_cmd = 'next';
        else if ($cmd === 'previous') $mpd_cmd = 'previous';
        else if ($cmd === 'volume') {
            $vol = intval($param);
            $mpd_cmd = 'setvol ' . $vol;
            $db = get_moode_db();
            if ($db) {
                @$db->exec("UPDATE cfg_system SET value='$vol' WHERE param='volknob'");
                @$db->exec("UPDATE cfg_system SET value='0' WHERE param='volmute'");
                $db->close();
            }
            exec('PATH=/usr/local/bin:/usr/bin:/bin /var/www/command/vol.sh ' . $vol . ' > /dev/null 2>&1 &');
        }
        else if ($cmd === 'playid') $mpd_cmd = 'playid ' . intval($param);
        else if ($cmd === 'seek') $mpd_cmd = 'seekcur ' . intval($param);
        else if ($cmd === 'repeat') $mpd_cmd = 'repeat ' . intval($param);
        else if ($cmd === 'random') $mpd_cmd = 'random ' . intval($param);
        else if ($cmd === 'clear') $mpd_cmd = 'clear';
        else if ($cmd === 'save_playlist') { $mpd_cmd = 'save "' . str_replace('"', '\"', $param) . '"'; }
        else if ($cmd === 'load_playlist') {
            $safe_param = str_replace('"', '\"', $param);
            send_mpd_command($socket, 'clear'); send_mpd_command($socket, 'load "' . $safe_param . '"'); $mpd_cmd = 'play';
        }
        else if ($cmd === 'delete_playlist') { $mpd_cmd = 'rm "' . str_replace('"', '\"', $param) . '"'; }
        else if ($cmd === 'addplay') {
            $type = $_GET['type'] ?? 'file'; $mode = $_GET['mode'] ?? 'play';
            $safe_param = str_replace('"', '\"', $param);
            $ext = strtolower(pathinfo($param, PATHINFO_EXTENSION));
            if (in_array($ext, ['pls', 'm3u', 'm3u8'])) $type = 'playlist';

            if ($mode === 'play') send_mpd_command($socket, 'clear');

            if ($type === 'album') send_mpd_command($socket, 'findadd album "' . $safe_param . '"');
            else if ($type === 'artist') send_mpd_command($socket, 'findadd artist "' . $safe_param . '"');
            else if ($type === 'playlist') send_mpd_command($socket, 'load "' . $safe_param . '"');
            else send_mpd_command($socket, 'add "' . $safe_param . '"');

            if ($mode === 'play') send_mpd_command($socket, 'play');
            echo json_encode(['success' => true]); exit;
        }

        if ($mpd_cmd) {
            send_mpd_command($socket, $mpd_cmd);
            echo json_encode(['success' => true]);
        } else {
            echo json_encode(['success' => false, 'error' => 'Comando non valido']);
        }
    }

    else if ($action === 'set_custom_cover') {
        $folder = $_POST['folder'] ?? '';
        if (isset($_FILES['cover']) && !empty($folder)) {
            $rel_dir = ltrim($folder, '/'); $hash = md5($rel_dir);
            $dest = HIFI_CACHE_DIR . '/' . $hash . '.jpg';
            if (!is_dir(HIFI_CACHE_DIR)) @mkdir(HIFI_CACHE_DIR, 0775, true);
            if (move_uploaded_file($_FILES['cover']['tmp_name'], $dest)) {
                echo json_encode(['success' => true, 'coverUrl' => 'cache/' . $hash . '.jpg']); exit;
            }
        }
        echo json_encode(['success' => false, 'error' => 'Upload fallito']); exit;
    }
    
    else if ($action === 'download_web_cover') {
        $folder = $_GET['folder'] ?? ''; $url = $_GET['url'] ?? '';
        if (empty($folder) || empty($url)) { echo json_encode(['success' => false, 'error' => 'Parametri mancanti']); exit; }
        $cleanFolder = ltrim(str_replace('..', '', $folder), '/');
        $abs_dir = '/mnt/' . $cleanFolder;
        if (!is_dir($abs_dir)) $abs_dir = '/var/lib/mpd/music/' . $cleanFolder;
        if (!is_dir($abs_dir)) { echo json_encode(['success' => false, 'error' => 'Cartella non trovata']); exit; }
        
        $options = [ "http" => [ "header" => "User-Agent: Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36\r\n" ] ];
        $context = stream_context_create($options);
        $imageData = @file_get_contents($url, false, $context);
        
        if (!$imageData) { echo json_encode(['success' => false, 'error' => 'Download rifiutato']); exit; }
        
        $coverFile = rtrim($abs_dir, '/') . '/folder.jpg';
        $result = @file_put_contents($coverFile, $imageData);
        
        if ($result !== false) {
            @chmod($coverFile, 0666);
            exec("php /var/www/command/thumb-gen.php > /dev/null 2>&1 &");
            echo json_encode(['success' => true]);
        } else {
            $hash = md5($cleanFolder);
            $cache_dest = HIFI_CACHE_DIR . '/' . $hash . '.jpg';
            if (!is_dir(HIFI_CACHE_DIR)) @mkdir(HIFI_CACHE_DIR, 0775, true);
            $cache_result = @file_put_contents($cache_dest, $imageData);
            if ($cache_result !== false) echo json_encode(['success' => true, 'note' => 'Salvata in cache locale']);
            else echo json_encode(['success' => false, 'error' => 'Permessi negati.']);
        }
        exit;
    }
} catch (\Throwable $e) {
    echo json_encode(['success' => false, 'error' => 'PHP Error']);
}

if ($socket) fclose($socket);
?>
