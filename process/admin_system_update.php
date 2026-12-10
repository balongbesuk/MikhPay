<?php
/**
 * MikhPay In-App System Updater
 * Memungkinkan pembaruan sistem langsung dari panel admin tanpa perlu login SSH ke VPS.
 */

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

header('Content-Type: application/json');

// Proteksi: Hanya admin mikhmon terautentikasi yang boleh mengakses
if (!isset($_SESSION["mikhmon"])) {
    http_response_code(403);
    echo json_encode(['status' => 'error', 'message' => 'Unauthorized. Silakan login admin terlebih dahulu.']);
    exit;
}

include_once(__DIR__ . '/../include/version.php');
include_once(__DIR__ . '/../include/csrf.php');

$action = isset($_GET['action']) ? $_GET['action'] : (isset($_POST['action']) ? $_POST['action'] : 'check');

$currentVersion = defined('MIKHPAY_VERSION') ? MIKHPAY_VERSION : '3.2.0';
$repoRawUrl = 'https://raw.githubusercontent.com/balongbesuk/MikhPay/main/changelog.md';
$repoZipUrl = 'https://github.com/balongbesuk/MikhPay/archive/refs/heads/main.zip';

/**
 * Helper cURL sederhana dan aman dengan timeout
 */
function fetchRemoteUrl($url, $timeout = 15) {
    if (!function_exists('curl_init')) {
        return @file_get_contents($url);
    }
    $ch = curl_init();
    curl_setopt_array($ch, [
        CURLOPT_URL => $url,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_TIMEOUT => $timeout,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_USERAGENT => 'MikhPay-Updater/' . (defined('MIKHPAY_VERSION') ? MIKHPAY_VERSION : '3.2')
    ]);
    $res = curl_exec($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    return ($httpCode === 200 && $res !== false) ? $res : false;
}

if ($action === 'check') {
    $remoteChangelog = fetchRemoteUrl($repoRawUrl);
    if (!$remoteChangelog) {
        echo json_encode([
            'status' => 'error',
            'message' => 'Gagal terhubung ke repositori GitHub. Pastikan server memiliki akses internet.',
            'current_version' => $currentVersion
        ]);
        exit;
    }

    if (preg_match('/^###\s+\[MikhPay\s+v([0-9.]+)\](?:\s*-\s*([0-9-]+))?/m', $remoteChangelog, $matches)) {
        $latestVersion = $matches[1];
        $releaseDate = isset($matches[2]) ? $matches[2] : '';
        $hasUpdate = version_compare($latestVersion, $currentVersion, '>');

        // Ambil info push/commit terakhir dari GitHub API
        $remoteCommitHash = '';
        $remoteCommitDate = '';
        $remoteCommitMsg = '';
        $commitRaw = fetchRemoteUrl('https://api.github.com/repos/balongbesuk/MikhPay/commits/main', 8);
        if ($commitRaw) {
            $commitJson = json_decode($commitRaw, true);
            if (is_array($commitJson) && !empty($commitJson['sha'])) {
                $remoteCommitHash = substr($commitJson['sha'], 0, 7);
                if (!empty($commitJson['commit']['committer']['date'])) {
                    $ts = strtotime($commitJson['commit']['committer']['date']);
                    if ($ts) {
                        $dt = new DateTime('@' . $ts);
                        $dt->setTimezone(new DateTimeZone('Asia/Jakarta'));
                        $remoteCommitDate = $dt->format('d M Y H:i') . ' WIB';
                    }
                }
                if (!empty($commitJson['commit']['message'])) {
                    $firstLine = strtok($commitJson['commit']['message'], "\r\n");
                    $remoteCommitMsg = mb_strimwidth($firstLine, 0, 90, '...');
                }
            }
        }

        // Cek commit lokal jika menggunakan Git
        $localCommitHash = '';
        $rootDir = realpath(__DIR__ . '/..');
        $canShell = function_exists('shell_exec') && !in_array('shell_exec', array_map('trim', explode(',', ini_get('disable_functions'))));
        if ($canShell && is_dir($rootDir . '/.git')) {
            $localOut = trim((string)@shell_exec('cd ' . escapeshellarg($rootDir) . ' && git log -1 --format="%h" 2>&1'));
            if (preg_match('/^[a-f0-9]{7,12}$/i', $localOut)) {
                $localCommitHash = $localOut;
            }
        }

        if (!$hasUpdate && !empty($remoteCommitHash) && !empty($localCommitHash) && strcasecmp($remoteCommitHash, $localCommitHash) !== 0) {
            $hasUpdate = true;
        }

        // Ambil kutipan changelog rilis terbaru
        $notes = '';
        $parts = preg_split('/^###\s+\[MikhPay\s+v[0-9.]+\]/m', $remoteChangelog);
        if (isset($parts[1])) {
            $notes = trim(substr($parts[1], 0, 1000));
        }

        echo json_encode([
            'status' => 'success',
            'current_version' => $currentVersion,
            'latest_version' => $latestVersion,
            'release_date' => $releaseDate,
            'has_update' => $hasUpdate,
            'remote_commit_hash' => $remoteCommitHash,
            'remote_commit_date' => $remoteCommitDate,
            'remote_commit_msg' => $remoteCommitMsg,
            'local_commit_hash' => $localCommitHash,
            'notes' => $notes,
            'git_detected' => is_dir(__DIR__ . '/../.git')
        ]);
        exit;
    }

    echo json_encode([
        'status' => 'error',
        'message' => 'Format changelog di repositori tidak dikenali.',
        'current_version' => $currentVersion
    ]);
    exit;
}

if ($action === 'apply') {
    // Validasi CSRF Token
    csrf_verify();

    $rootDir = realpath(__DIR__ . '/..');
    $outputLog = [];
    $updateSuccess = false;
    $methodUsed = '';

    // Opsi 1: Prioritaskan Git jika folder .git ada dan shell_exec diizinkan
    $canShell = function_exists('shell_exec') && !in_array('shell_exec', array_map('trim', explode(',', ini_get('disable_functions'))));
    $hasGit = is_dir($rootDir . '/.git');

    if ($canShell && $hasGit) {
        $gitCheck = @shell_exec('git --version 2>&1');
        if (!empty($gitCheck) && strpos(strtolower($gitCheck), 'git version') !== false) {
            $methodUsed = 'git';
            $gitCmd = 'cd ' . escapeshellarg($rootDir) . ' && git fetch origin main 2>&1 && git pull origin main 2>&1';
            $gitOutput = @shell_exec($gitCmd);
            $outputLog[] = "Eksekusi Git: " . trim($gitOutput);

            if (strpos($gitOutput, 'Updating') !== false || strpos($gitOutput, 'Already up to date') !== false || strpos($gitOutput, 'Fast-forward') !== false) {
                $updateSuccess = true;
            }
        }
    }

    // Opsi 2: Fallback unduh berkas ZIP resmi jika Git tidak tersedia
    if (!$updateSuccess) {
        $methodUsed = 'zip_download';
        $tempZip = $rootDir . '/data/update_latest.zip';
        $zipData = fetchRemoteUrl($repoZipUrl, 60);

        if ($zipData) {
            @file_put_contents($tempZip, $zipData);
            if (file_exists($tempZip) && filesize($tempZip) > 1000) {
                if (class_exists('ZipArchive')) {
                    $zip = new ZipArchive();
                    if ($zip->open($tempZip) === true) {
                        // Daftar folder/file yang TIDAK BOLEH ditimpa untuk menjaga data pengguna
                        $protectedPaths = ['data/', 'voucher/', 'logs/', '.env.php', 'include/config.php'];

                        for ($i = 0; $i < $zip->numFiles; $i++) {
                            $stat = $zip->statIndex($i);
                            $name = $stat['name'];
                            // Hilangkan folder root pembungkus dari GitHub zip (MikhPay-main/)
                            $relName = preg_replace('/^[^\/]+\//', '', $name);
                            if (empty($relName)) continue;

                            // Tolak entri ZIP berbahaya (Zip Slip): path absolut atau
                            // mengandung ".." yang bisa menulis ke luar web root.
                            if ($relName[0] === '/' || strpos($relName, '..') !== false) {
                                $outputLog[] = "Entri ZIP berbahaya ditolak: " . $relName;
                                continue;
                            }
                            // Pertahanan berlapis: pastikan target tetap di dalam web root.
                            $targetDir = realpath(dirname($rootDir . '/' . $relName));
                            if ($targetDir === false) {
                                // Direktori belum ada: validasi tiap segmen path hasil normalisasi.
                                $parts = explode('/', str_replace('\\', '/', $relName));
                                $depth = 0;
                                $isSafe = true;
                                foreach ($parts as $part) {
                                    if ($part === '..') { $depth--; } elseif ($part !== '' && $part !== '.') { $depth++; }
                                    if ($depth < 0) { $isSafe = false; break; }
                                }
                                if (!$isSafe) {
                                    $outputLog[] = "Entri ZIP berbahaya ditolak: " . $relName;
                                    continue;
                                }
                            } elseif ($targetDir !== $rootDir && strpos($targetDir, $rootDir . '/') !== 0) {
                                $outputLog[] = "Entri ZIP berbahaya ditolak: " . $relName;
                                continue;
                            }

                            // Lewati folder/file terlindungi
                            $skip = false;
                            foreach ($protectedPaths as $p) {
                                if (strpos($relName, $p) === 0 || $relName === rtrim($p, '/')) {
                                    $skip = true;
                                    break;
                                }
                            }
                            if ($skip) continue;

                            $targetPath = $rootDir . '/' . $relName;
                            if (substr($relName, -1) === '/') {
                                if (!is_dir($targetPath)) @mkdir($targetPath, 0755, true);
                            } else {
                                $dir = dirname($targetPath);
                                if (!is_dir($dir)) @mkdir($dir, 0755, true);
                                $contents = $zip->getFromIndex($i);
                                @file_put_contents($targetPath, $contents);
                            }
                        }
                        $zip->close();
                        $updateSuccess = true;
                        $outputLog[] = "Ekstraksi ZIP berhasil.";
                    } else {
                        $outputLog[] = "Gagal membuka berkas ZIP pembaruan.";
                    }
                } else {
                    $outputLog[] = "Ekstensi ZipArchive PHP tidak aktif di server.";
                }
                @unlink($tempZip);
            } else {
                $outputLog[] = "Berkas ZIP pembaruan tidak valid atau kosong.";
            }
        } else {
            $outputLog[] = "Gagal mengunduh berkas ZIP dari GitHub.";
        }
    }

    if ($updateSuccess) {
        // Bersihkan OPcache jika server mengaktifkannya
        if (function_exists('opcache_reset')) {
            @opcache_reset();
        }

        // Baca ulang versi rilis terbaru setelah update
        $newVersion = $currentVersion;
        $newChangelog = @file_get_contents($rootDir . '/changelog.md');
        if ($newChangelog && preg_match('/^###\s+\[MikhPay\s+v([0-9.]+)\]/m', $newChangelog, $m)) {
            $newVersion = $m[1];
        }

        if (function_exists('writeAppLog')) {
            writeAppLog('SYSTEM_UPDATE', "Pembaruan sistem berhasil diterapkan ke versi v{$newVersion} via {$methodUsed}.");
        }

        echo json_encode([
            'status' => 'success',
            'message' => "Pembaruan berhasil diterapkan! Sistem kini berjalan pada versi v{$newVersion}.",
            'new_version' => $newVersion,
            'method' => $methodUsed,
            'log' => implode(' | ', $outputLog)
        ]);
        exit;
    }

    echo json_encode([
        'status' => 'error',
        'message' => 'Pembaruan otomatis gagal dieksekusi. Periksa izin penulisan (chmod/chown) folder server Anda.',
        'method' => $methodUsed,
        'log' => implode(' | ', $outputLog)
    ]);
    exit;
}

echo json_encode(['status' => 'error', 'message' => 'Aksi tidak valid.']);
exit;
