<?php
defined('BASEPATH') OR exit('No direct script access allowed');

require_once APPPATH . 'libraries/Upload_guard.php';

/**
 * Every $this->upload->do_upload() in the app now runs Upload_guard after
 * CodeIgniter saves the file. A file that fails is deleted and do_upload()
 * returns false with the reason in display_errors(), exactly like a normal
 * upload error, so the existing controllers need no change.
 *
 * This also covers the places that use allowed_types = '*': they now accept
 * only the safe types listed in Upload_guard::$types.
 */
class MY_Upload extends CI_Upload
{
    public function do_upload($field = 'userfile')
    {
        if (!parent::do_upload($field)) {
            return false;
        }

        $path = $this->upload_path . $this->file_name;
        $allowed = ($this->allowed_types === '*' || empty($this->allowed_types))
            ? null
            : (array) $this->allowed_types;

        // The name the browser sent may hide a second extension (photo.php.jpg).
        $verdict = Upload_guard::check($path, $this->client_name, $allowed);
        if ($verdict === true && $this->client_name !== $this->file_name) {
            $verdict = Upload_guard::check($path, $this->file_name, $allowed);
        }

        if ($verdict !== true) {
            @unlink($path);
            $this->file_name = '';
            $this->set_error($verdict, 'info');
            log_message('error', 'Upload refused (' . $field . '): ' . $verdict);
            return false;
        }

        // A re-drawn picture has a new size.
        clearstatcache(true, $path);
        $this->file_size = round(filesize($path) / 1024, 2);
        return true;
    }
}
