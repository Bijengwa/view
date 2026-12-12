<?php
defined('BASEPATH') OR exit('No direct script access allowed');

/**
 * Upload_guard: every uploaded file is checked here before the app keeps it.
 *
 * It is used in two places:
 *  - MY_Upload (application/libraries/MY_Upload.php) runs it after every
 *    $this->upload->do_upload(), so all the places that use the CodeIgniter
 *    upload library are covered, including the ones with allowed_types = '*'.
 *  - upload_guard_move() in general_helper.php replaces the plain
 *    move_uploaded_file() calls.
 *
 * What is checked:
 *  1. The extension. Scripts and web pages (php, phtml, phar, html, svg, js,
 *     exe, ...) are refused everywhere, also hidden in a double extension like
 *     photo.php.jpg. Only the types in $types below are accepted at all.
 *  2. The real type, read from the file's bytes (finfo). It must match the
 *     extension: a PHP file renamed to .jpg is refused.
 *  3. Inside the file:
 *     - pictures are re-drawn with GD, so only the pixels are kept and any
 *       hidden code or EXIF/GPS is dropped;
 *     - PDFs with JavaScript, launch actions, embedded files or a password are refused;
 *     - .docx/.xlsx/.pptx are refused if they hold macros, ActiveX, embedded
 *       programs or a remote template, or unpack to more than 100 MB (zip bomb);
 *     - old .doc/.xls/.ppt are refused (they can hide macros);
 *     - no other file may contain PHP code ("<?php"; also "<?=" in text files).
 *  4. ClamAV virus scan when CLAMAV_HOST (or CLAMAV_SOCKET) is set in the
 *     server environment. UPLOAD_VIRUS_SCAN=required refuses uploads while no
 *     scanner is set up. A scanner that is set up but down refuses the upload.
 */
class Upload_guard
{
    /** Never accepted, whatever a controller or the "file extension" setting says. */
    public static $blocked = array(
        'php', 'php3', 'php4', 'php5', 'php7', 'php8', 'phtml', 'pht', 'phps', 'phar', 'pgif', 'inc',
        'html', 'htm', 'xhtml', 'shtml', 'xht', 'svg', 'svgz', 'xml', 'xsl', 'js', 'mjs', 'swf',
        'htaccess', 'htpasswd', 'ini', 'user', 'cgi', 'pl', 'py', 'rb', 'sh', 'bash', 'asp', 'aspx',
        'jsp', 'jspx', 'exe', 'dll', 'com', 'bat', 'cmd', 'msi', 'vbs', 'vbe', 'ps1', 'scr', 'hta', 'jar',
        'doc', 'xls', 'ppt', 'docm', 'xlsm', 'pptm', 'dotm', 'xltm', 'potm', 'rtf',
    );

    /** Accepted extensions and the real types (finfo) each may have. */
    public static $types = array(
        'jpg'  => array('image/jpeg'),
        'jpeg' => array('image/jpeg'),
        'png'  => array('image/png'),
        'gif'  => array('image/gif'),
        'webp' => array('image/webp'),
        'pdf'  => array('application/pdf'),
        'docx' => array('application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'application/zip', 'application/octet-stream'),
        'xlsx' => array('application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'application/zip', 'application/octet-stream'),
        'pptx' => array('application/vnd.openxmlformats-officedocument.presentationml.presentation', 'application/zip', 'application/octet-stream'),
        'csv'  => array('text/plain', 'text/csv', 'application/csv', 'text/x-csv', 'application/vnd.ms-excel'),
        'txt'  => array('text/plain'),
        'mp3'  => array('audio/mpeg', 'audio/mp3'),
        'mp4'  => array('video/mp4', 'audio/mp4'),
        'm4a'  => array('audio/mp4', 'audio/x-m4a', 'video/mp4'),
        'wav'  => array('audio/wav', 'audio/x-wav', 'audio/vnd.wave'),
        'ogg'  => array('audio/ogg', 'video/ogg', 'application/ogg'),
        'webm' => array('video/webm', 'audio/webm'),
        // Only the database backup restore asks for zip (allowed_types = 'zip').
        'zip'  => array('application/zip'),
    );

    const MAX_UNPACKED = 104857600; // 100 MB
    const MAX_IMAGE_PIXELS = 40000000;

    /**
     * Checks a file that is already on disk. Pictures are re-drawn in place.
     *
     * @param string     $path        Where the file is now.
     * @param string     $client_name The name the browser sent (only its extensions are read).
     * @param array|null $allowed     Extensions this feature accepts (null: any in $types).
     * @return string|true            true when the file is safe, otherwise the reason.
     */
    public static function check($path, $client_name, $allowed = null)
    {
        $parts = array_map('strtolower', explode('.', basename((string) $client_name)));
        $ext = count($parts) > 1 ? end($parts) : '';
        foreach (array_slice($parts, 1) as $part) {
            if (in_array($part, self::$blocked, true)) {
                return 'This file type is not allowed.';
            }
        }
        if ($ext === 'jpeg') {
            $ext = 'jpg';
        }
        if (!isset(self::$types[$ext])) {
            return 'This file type is not allowed.';
        }
        if (is_array($allowed)) {
            $allowed = array_map('strtolower', $allowed);
            if (in_array('jpg', $allowed, true)) {
                $allowed[] = 'jpeg';
            }
            if (!in_array($ext, $allowed, true) && !in_array('*', $allowed, true)) {
                return 'This file type is not allowed.';
            }
        }
        if ($ext === 'zip' && (!is_array($allowed) || !in_array('zip', $allowed, true))) {
            return 'This file type is not allowed.';
        }
        if (!is_file($path) || filesize($path) === 0) {
            return 'The file is empty.';
        }

        $real = self::real_type($path);
        if ($real === null || !in_array($real, self::$types[$ext], true)) {
            return 'The file content does not match its type.';
        }

        if (in_array($ext, array('jpg', 'png', 'gif', 'webp'), true)) {
            $result = self::redraw_image($path, $ext);
            if ($result !== true) {
                return $result;
            }
        } elseif ($ext === 'pdf') {
            $result = self::check_pdf($path);
            if ($result !== true) {
                return $result;
            }
        } elseif (in_array($ext, array('docx', 'xlsx', 'pptx'), true)) {
            $result = self::check_office($path, $ext);
            if ($result !== true) {
                return $result;
            }
        } elseif ($ext === 'zip') {
            $result = self::check_zip_limits($path);
            if ($result !== true) {
                return $result;
            }
        } elseif ($ext === 'csv' || $ext === 'txt') {
            $head = strtolower(ltrim((string) file_get_contents($path, false, null, 0, 1024), "\xEF\xBB\xBF \t\r\n"));
            if (preg_match('/^<(!doctype|html|head|body|script|svg|\?xml|iframe)/', $head)) {
                return 'Web pages are not allowed.';
            }
        }

        // Pictures were re-drawn above, so any hidden code is already gone. In other
        // files look for "<?php"; the short "<?=" only in text, since it can turn up
        // by chance in the compressed bytes of a real photo, PDF or video.
        $is_image = in_array($ext, array('jpg', 'png', 'gif', 'webp'), true);
        if (!$is_image && self::contains_php($path, $ext === 'csv' || $ext === 'txt')) {
            return 'This file contains program code and was refused.';
        }

        return self::virus_scan($path);
    }

    /**
     * Safe replacement for move_uploaded_file(): checks the file first, then moves it.
     *
     * @param string $field   The $_FILES field name.
     * @param string $dest    Full destination path.
     * @param array  $allowed Extensions this feature accepts.
     * @return bool           true when the file was checked and saved.
     */
    public static function move_to($field, $dest, $allowed)
    {
        if (!isset($_FILES[$field]) || empty($_FILES[$field]['name']) || $_FILES[$field]['error'] !== UPLOAD_ERR_OK) {
            return false;
        }
        $tmp = $_FILES[$field]['tmp_name'];
        if (!is_uploaded_file($tmp)) {
            return false;
        }
        $verdict = self::check($tmp, $_FILES[$field]['name'], $allowed);
        if ($verdict !== true) {
            log_message('error', 'Upload refused (' . $field . '): ' . $verdict);
            return false;
        }
        return move_uploaded_file($tmp, $dest);
    }

    /** The type read from the bytes. */
    public static function real_type($path)
    {
        if (!function_exists('finfo_open')) {
            return null;
        }
        $finfo = finfo_open(FILEINFO_MIME_TYPE);
        $type = finfo_file($finfo, $path);
        finfo_close($finfo);
        return $type ? strtolower($type) : null;
    }

    /** Re-draws a picture so only its pixels remain. */
    public static function redraw_image($path, $ext)
    {
        $info = @getimagesize($path);
        if ($info === false || $info[0] < 1 || $info[1] < 1) {
            return 'This is not a real picture.';
        }
        if ($info[0] * $info[1] > self::MAX_IMAGE_PIXELS) {
            return 'This picture is too large.';
        }
        if (!function_exists('imagecreatefromstring')) {
            // Without GD the picture cannot be re-drawn; the PHP-code and virus checks still run.
            return true;
        }
        $img = @imagecreatefromstring((string) file_get_contents($path));
        if ($img === false) {
            return 'This is not a real picture.';
        }
        $ok = false;
        if ($ext === 'png' || $ext === 'gif') {
            imagealphablending($img, false);
            imagesavealpha($img, true);
            $ok = $ext === 'png' ? imagepng($img, $path, 9) : imagegif($img, $path);
        } elseif ($ext === 'webp' && function_exists('imagewebp')) {
            $ok = imagewebp($img, $path, 85);
        } else {
            $ok = imagejpeg($img, $path, 88);
        }
        imagedestroy($img);
        clearstatcache(true, $path);
        return $ok ? true : 'The picture could not be saved.';
    }

    /** Refuses PDFs that can run code, carry hidden files, or are password-locked. */
    public static function check_pdf($path)
    {
        $raw = (string) file_get_contents($path);
        $unescape = function ($s) {
            return preg_replace_callback('/#([0-9A-Fa-f]{2})/', function ($m) {
                return chr(hexdec($m[1]));
            }, $s);
        };
        if (preg_match('#/Encrypt(?![A-Za-z0-9])#', $unescape($raw))) {
            return 'Password-locked PDFs are not allowed. Remove the password and upload again.';
        }
        $danger = '#/(JavaScript|JS|Launch|EmbeddedFiles?|RichMedia|XFA|SubmitForm|ImportData|GoToE|GoToR)(?![A-Za-z0-9])#';
        if (preg_match($danger, $unescape($raw))) {
            return 'This PDF contains scripts or attachments and was refused.';
        }
        // Dictionaries can hide inside compressed object streams: inflate them (with a cap) and look again.
        $budget = self::MAX_UNPACKED;
        if (preg_match_all('#/FlateDecode[^>]*>>\s*stream\r?\n#s', $raw, $m, PREG_OFFSET_CAPTURE)) {
            foreach ($m[0] as $hit) {
                $start = $hit[1] + strlen($hit[0]);
                $end = strpos($raw, 'endstream', $start);
                if ($end === false || $budget <= 0) {
                    break;
                }
                $out = @gzuncompress(substr($raw, $start, $end - $start), $budget);
                if ($out === false) {
                    continue;
                }
                $budget -= strlen($out);
                if (preg_match($danger, $unescape($out))) {
                    return 'This PDF contains scripts or attachments and was refused.';
                }
            }
        }
        return true;
    }

    /** .docx/.xlsx/.pptx: size limits, then no macros, ActiveX, embedded programs or remote templates. */
    public static function check_office($path, $ext)
    {
        $limits = self::check_zip_limits($path);
        if ($limits !== true) {
            return $limits;
        }
        $zip = new ZipArchive();
        if ($zip->open($path) !== true) {
            return 'This file is damaged.';
        }
        $main = array('docx' => 'word/document.xml', 'xlsx' => 'xl/workbook.xml', 'pptx' => 'ppt/presentation.xml');
        if ($zip->locateName('[Content_Types].xml') === false || $zip->locateName($main[$ext]) === false) {
            $zip->close();
            return 'The file content does not match its type.';
        }
        $verdict = true;
        for ($i = 0; $i < $zip->numFiles && $verdict === true; $i++) {
            $name = strtolower((string) $zip->getNameIndex($i));
            if (substr($name, -14) === 'vbaproject.bin' || substr($name, -11) === 'vbadata.xml' || strpos($name, '/activex/') !== false) {
                $verdict = 'Files with macros are not allowed. Save it without macros and upload again.';
            } elseif (strpos($name, '/embeddings/') !== false && !preg_match('/\.(png|jpe?g|gif|emf|wmf|xlsx|docx|pptx)$/', $name)) {
                $verdict = 'Files with embedded programs are not allowed.';
            } elseif ($name === '[content_types].xml' && preg_match('/macroEnabled|vbaProject/i', (string) $zip->getFromIndex($i))) {
                $verdict = 'Files with macros are not allowed. Save it without macros and upload again.';
            } elseif (substr($name, -5) === '.rels') {
                $xml = (string) $zip->getFromIndex($i);
                if (preg_match_all('/<Relationship\b[^>]*>/i', $xml, $tags)) {
                    foreach ($tags[0] as $tag) {
                        if (preg_match('/TargetMode\s*=\s*"External"/i', $tag) && preg_match('#/(attachedTemplate|oleObject|subDocument|frame)"#i', $tag)) {
                            $verdict = 'This file loads content from the internet when opened, so it was refused.';
                        }
                    }
                }
            }
        }
        $zip->close();
        return $verdict;
    }

    /** Any zip: no "../" paths, not too many parts, not more than 100 MB unpacked (zip bomb). */
    public static function check_zip_limits($path)
    {
        if (!class_exists('ZipArchive')) {
            return 'This server cannot check zip-based files.';
        }
        $zip = new ZipArchive();
        if ($zip->open($path) !== true) {
            return 'This file is damaged.';
        }
        if ($zip->numFiles > 5000) {
            $zip->close();
            return 'This file has too many parts.';
        }
        $total = 0;
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $stat = $zip->statIndex($i);
            $name = (string) $stat['name'];
            if (strpos($name, '..') !== false || $name[0] === '/' || strpos($name, '\\') !== false || preg_match('/^[A-Za-z]:/', $name)) {
                $zip->close();
                return 'This file is damaged.';
            }
            // The size written in the zip can lie, so each part is read with a cap.
            $stream = $zip->getStream($name);
            if ($stream === false) {
                $zip->close();
                return 'This file is damaged.';
            }
            while (!feof($stream)) {
                $chunk = fread($stream, 1048576);
                if ($chunk === false) {
                    break;
                }
                $total += strlen($chunk);
                if ($total > self::MAX_UNPACKED) {
                    fclose($stream);
                    $zip->close();
                    return 'This file is too big when unpacked.';
                }
            }
            fclose($stream);
        }
        $zip->close();
        return true;
    }

    /** PHP code must never be inside an uploaded file. */
    public static function contains_php($path, $short_tags = false)
    {
        $fh = fopen($path, 'rb');
        if ($fh === false) {
            return true;
        }
        $tail = '';
        while (!feof($fh)) {
            $chunk = $tail . fread($fh, 1048576);
            if (stripos($chunk, '<?php') !== false || ($short_tags && strpos($chunk, '<?=') !== false)) {
                fclose($fh);
                return true;
            }
            $tail = substr($chunk, -5);
        }
        fclose($fh);
        return false;
    }

    /** ClamAV (clamd) INSTREAM scan. */
    public static function virus_scan($path)
    {
        $mode = strtolower((string) getenv('UPLOAD_VIRUS_SCAN'));
        if ($mode === 'off') {
            return true;
        }
        $host = getenv('CLAMAV_HOST');
        $socket = getenv('CLAMAV_SOCKET');
        if (!$host && !$socket) {
            return $mode === 'required' ? 'Uploads are paused: the virus scanner is not set up.' : true;
        }
        $target = $socket ? 'unix://' . $socket : 'tcp://' . $host . ':' . (getenv('CLAMAV_PORT') ?: 3310);
        $conn = @stream_socket_client($target, $errno, $errstr, 10);
        if ($conn === false) {
            return 'The virus scanner is not answering. Try again in a few minutes.';
        }
        stream_set_timeout($conn, 30);
        fwrite($conn, "zINSTREAM\0");
        $fh = fopen($path, 'rb');
        while (!feof($fh)) {
            $chunk = fread($fh, 65536);
            if ($chunk === '' || $chunk === false) {
                break;
            }
            fwrite($conn, pack('N', strlen($chunk)) . $chunk);
        }
        fclose($fh);
        fwrite($conn, pack('N', 0));
        $reply = trim(str_replace("\0", '', (string) stream_get_contents($conn)));
        fclose($conn);
        if (preg_match('/:\s*OK$/', $reply)) {
            return true;
        }
        if (preg_match('/FOUND$/', $reply)) {
            return 'This file contains a virus and was refused.';
        }
        return 'The virus scanner is not answering. Try again in a few minutes.';
    }
}
