<?php
/**
 * Plugin Name: Matric Importer (CSV chunked) - v2
 * Description: Admin CSV importer for matric results (chunked AJAX import). Supports up to 12 subjects. Safe, resumable, and header-aware.
 * Version: 2.0
 * Author: Siyabonga Majola
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class Matric_Importer_V2 {
    private $table;
    private $max_subjects = 12;
    private $rows_per_chunk = 500; // default chunk size (can be overridden in UI)

    public function __construct() {
        global $wpdb;
        $this->table = $wpdb->prefix . 'matric_results';

        add_action( 'admin_menu', array( $this, 'admin_menu' ) );
        add_action( 'wp_ajax_matric_import_start', array( $this, 'ajax_start' ) );
        add_action( 'wp_ajax_matric_import_chunk', array( $this, 'ajax_chunk' ) );
        register_activation_hook( __FILE__, array( $this, 'activate' ) );
    }

    /**
     * Create table if it doesn't exist. Keeps columns stable for up to 12 subjects.
     */
    public function activate() {
        global $wpdb;
        $charset = $wpdb->get_charset_collate();

        // build column definitions avoiding trailing comma problems
        $cols = array(
            "id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY",
            "province_name VARCHAR(50) DEFAULT NULL",
            "emis_number VARCHAR(50) DEFAULT NULL",
            "center_name VARCHAR(200) DEFAULT NULL",
            "exam_number VARCHAR(50) DEFAULT NULL",
            "type_of_achievement VARCHAR(200) DEFAULT NULL",
        );

        for ($i = 1; $i <= $this->max_subjects; $i++) {
            $cols[] = "subject_code{$i} VARCHAR(100) DEFAULT NULL";
            $cols[] = "subject_name{$i} VARCHAR(200) DEFAULT NULL";
        }

        // other helper fields matching your existing phpMyAdmin structure
        $cols[] = "province VARCHAR(200) DEFAULT NULL";
        $cols[] = "center_code VARCHAR(50) DEFAULT NULL";
        $cols[] = "center_letter VARCHAR(50) DEFAULT NULL";
        $cols[] = "flag VARCHAR(50) DEFAULT NULL";
        $cols[] = "achievement VARCHAR(200) DEFAULT NULL";
        $cols[] = "subject_code8 VARCHAR(50) DEFAULT NULL";
        // (subject_code8..12/name8..12 are already included above but keeping fields consistent
        $cols[] = "source_file VARCHAR(255) DEFAULT NULL";

        $sql = "CREATE TABLE IF NOT EXISTS {$this->table} (" . implode(",\n", $cols) . ",\n INDEX (exam_number) \n) $charset;";

        require_once( ABSPATH . 'wp-admin/includes/upgrade.php' );
        dbDelta( $sql );

        // logs table (optional)
        $logs_table = $wpdb->prefix . 'matric_results_logs';
        $sql_logs = "CREATE TABLE IF NOT EXISTS {$logs_table} (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            exam_id VARCHAR(50) DEFAULT NULL,
            searched_at DATETIME DEFAULT CURRENT_TIMESTAMP
        ) $charset;";
        dbDelta( $sql_logs );
    }

    public function admin_menu() {
        add_management_page(
            'Matric Import',
            'Matric Import',
            'manage_options',
            'matric-import-v2',
            array( $this, 'render_page' )
        );
    }

    public function render_page() {
        if ( ! current_user_can( 'manage_options' ) ) wp_die('Insufficient privileges');

        $nonce = wp_create_nonce( 'matric_import_nonce_v2' );
        // keep markup and style similar to your theme's look
        ?>
        <div class="wrap">
            <h1>Matric CSV Importer (v2)</h1>
            <p>Upload the combined CSV (UTF-8). This importer reads in safe AJAX chunks and supports 12 subjects.</p>

            <form id="matric-import-form" method="post" enctype="multipart/form-data">
                <?php wp_nonce_field( 'matric_import_upload_v2', 'matric_import_upload_nonce' ); ?>
                <input type="file" name="matric_csv_file" accept=".csv" required />
                <label style="margin-left:1rem">
                    Chunk size:
                    <input type="number" name="chunk_size" value="<?php echo esc_attr($this->rows_per_chunk); ?>" min="50" max="5000" />
                </label>
                <label style="margin-left:1rem">
                    <select name="dryrun">
                        <option value="0">Import</option>
                        <option value="1">Dry run (do not write)</option>
                    </select>
                </label>
                <input type="submit" class="button button-primary" value="Upload & Start" style="margin-left:1rem" />
            </form>

            <div id="matric-import-status" style="display:none;margin-top:20px;">
                <div id="progress" style="width:100%;background:#eee;border:1px solid #ccc;">
                    <div id="progress-bar" style="width:0%;height:26px;background:#0073aa;color:#fff;text-align:center;">0%</div>
                </div>
                <pre id="matric-import-log" style="height:300px;overflow:auto;border:1px solid #ddd;padding:10px;"></pre>
            </div>
        </div>

        <script>
        (function($){
            var nonce = '<?php echo esc_js($nonce); ?>';

            $('#matric-import-form').on('submit', function(e){
                e.preventDefault();
                var form = this;
                var fd = new FormData(form);
                fd.append('action','matric_import_start');
                fd.append('security', nonce);

                $('#matric-import-log').text('Uploading...\n');
                $.ajax({
                    url: ajaxurl,
                    method: 'POST',
                    data: fd,
                    processData: false,
                    contentType: false,
                    timeout: 0 // allow long upload, but still be cautious server-side
                }).done(function(resp){
                    if(!resp.success){
                        $('#matric-import-log').append('ERROR: ' + (resp.data||resp) );
                        return;
                    }
                    var data = resp.data;
                    $('#matric-import-status').show();
                    // start at offset 0
                    matric_import_chunk(data.file, 0, parseInt(data.total_lines), parseInt(data.chunk_size), parseInt(data.dryrun) );
                }).fail(function(xhr, status, err){
                    $('#matric-import-log').append('Upload failed: ' + (err || status) + '\n');
                });
            });

            function matric_import_chunk(file, offset, total, chunk_size, dryrun){
                $('#matric-import-log').append('Requesting chunk ' + offset + ' / ' + total + '\n');
                $.post(ajaxurl, {
                    action: 'matric_import_chunk',
                    security: nonce,
                    file: file,
                    offset: offset,
                    chunk_size: chunk_size,
                    dryrun: dryrun
                }, function(resp){
                    if(!resp.success){
                        $('#matric-import-log').append('Chunk error: ' + (resp.data||JSON.stringify(resp)) + '\n'); return;
                    }

                    // append concise chunk log
                    $('#matric-import-log').append(resp.data.log_summary + '\n');

                    var processed = Math.min(offset + chunk_size, total);
                    var pct = Math.round((processed/total)*100);
                    $('#progress-bar').css('width',pct+'%').text(pct+'%');

                    if(processed < total){
                        // small delay to avoid hammering server
                        setTimeout(function(){
                            matric_import_chunk(file, processed, total, chunk_size, dryrun);
                        }, 150);
                    } else {
                        $('#matric-import-log').append('Import finished. Processed: ' + processed + '\n');
                    }
                }, 'json').fail(function(xhr){
                    $('#matric-import-log').append('AJAX chunk failed: ' + (xhr.statusText || xhr.status) + '\n');
                });
            }
        })(jQuery);
        </script>
        <?php
    }

    /**
     * Handle initial upload: store file in wp_uploads and return path + total lines.
     */
    public function ajax_start() {
        if ( ! current_user_can( 'manage_options' ) ) wp_send_json_error('Insufficient privileges');
        check_ajax_referer( 'matric_import_nonce_v2', 'security' );

        if ( empty( $_FILES['matric_csv_file'] ) ) wp_send_json_error('No file uploaded');

        $file = $_FILES['matric_csv_file'];
        if ( $file['error'] ) wp_send_json_error('Upload error ' . $file['error']);

        $ext = strtolower( pathinfo( $file['name'], PATHINFO_EXTENSION ) );
        if ( $ext !== 'csv' ) wp_send_json_error('Please upload .csv');

        require_once( ABSPATH . 'wp-admin/includes/file.php' );
        $overrides = array( 'test_form' => false );
        $upload = wp_handle_upload( $file, $overrides );
        if ( isset( $upload['error'] ) ) wp_send_json_error( $upload['error'] );

        $file_path = $upload['file'];

        // Count lines efficiently (SplFileObject)
        $total = 0;
        try {
            $f = new SplFileObject($file_path, 'r');
            $f->seek(PHP_INT_MAX);
            $total = $f->key() + 1;
        } catch (Exception $e) {
            // fallback
            $fh = fopen($file_path, 'r');
            if (!$fh) wp_send_json_error('Unable to open uploaded file');
            while ( fgets($fh) !== false ) $total++;
            fclose($fh);
        }

        // store metadata transient keyed by hashed file path
        $meta_key = 'matric_import_' . md5($file_path);
        $meta = array( 'file' => $file_path, 'total' => $total );
        set_transient( $meta_key, $meta, HOUR_IN_SECONDS );

        $chunk_size = isset($_POST['chunk_size']) ? intval($_POST['chunk_size']) : $this->rows_per_chunk;
        $dryrun = isset($_POST['dryrun']) ? intval($_POST['dryrun']) : 0;

        wp_send_json_success( array( 'file' => $file_path, 'total_lines' => $total, 'chunk_size' => $chunk_size, 'dryrun' => $dryrun ) );
    }

    /**
     * Read a chunk and insert/upsert rows.
     */
    public function ajax_chunk() {
        if ( ! current_user_can( 'manage_options' ) ) wp_send_json_error('Insufficient privileges');
        check_ajax_referer( 'matric_import_nonce_v2', 'security' );

        $file = isset($_POST['file']) ? sanitize_text_field($_POST['file']) : '';
        $offset = isset($_POST['offset']) ? intval($_POST['offset']) : 0;
        $chunk_size = isset($_POST['chunk_size']) ? intval($_POST['chunk_size']) : $this->rows_per_chunk;
        $dryrun = isset($_POST['dryrun']) ? boolval(intval($_POST['dryrun'])) : false;

        if ( ! file_exists( $file ) ) wp_send_json_error('Uploaded file missing on server');

        global $wpdb;
        set_time_limit(0);

        $handle = fopen($file, 'r');
        if (!$handle) wp_send_json_error('Unable to open file');

        // read first line to detect header
        $firstLine = fgets($handle);
        if ($firstLine === false) { fclose($handle); wp_send_json_error('Empty file'); }
        $firstCols = str_getcsv($firstLine);
        $has_header = false;
        foreach($firstCols as $c){ if (preg_match('/exam|province|center|subject/i', $c)){ $has_header = true; break; } }

        $start = $has_header ? 1 + $offset : $offset;

        // skip to start line
        rewind($handle);
        for ($i = 0; $i < $start; $i++){
            if (feof($handle)) break;
            fgets($handle);
        }

        $lines_processed = 0;
        $inserted = 0;
        $updated = 0;
        $skipped = 0;

        $header = $has_header ? $firstCols : null;

        while ($lines_processed < $chunk_size && !feof($handle)) {
            $line = fgets($handle);
            if ($line === false) break;
            $lines_processed++;

            $cols = str_getcsv($line);
            if (!$cols || count($cols) < 1) {
                $skipped++;
                continue;
            }

            // Map by header if present, else fallback to typical mapping
            if ($has_header && $header) {
                $assoc = array();
                foreach ($header as $idx => $colname) {
                    $key = trim(strtolower(preg_replace('/[^a-z0-9_]/i','_',$colname)));
                    $assoc[$key] = isset($cols[$idx]) ? trim($cols[$idx]) : '';
                }
            } else {
                // fallback mapping based on sample layout (update if your CSV differs)
                $assoc = array();
                $assoc['province'] = isset($cols[0]) ? trim($cols[0]) : '';
                $assoc['center_code'] = isset($cols[1]) ? trim($cols[1]) : '';
                $assoc['center_letter'] = isset($cols[2]) ? trim($cols[2]) : '';
                $assoc['center_name'] = isset($cols[3]) ? trim($cols[3]) : '';
                $assoc['exam_number'] = isset($cols[4]) ? trim($cols[4]) : '';
                $assoc['flag'] = isset($cols[5]) ? trim($cols[5]) : '';
                $assoc['achievement'] = isset($cols[6]) ? trim($cols[6]) : '';
                $idx = 7;
                for ($s=1;$s <= $this->max_subjects; $s++){
                    $assoc["subject_code{$s}"] = isset($cols[$idx]) ? trim($cols[$idx]) : ''; $idx++;
                }
                for ($s=1;$s <= $this->max_subjects; $s++){
                    $assoc["subject_name{$s}"] = isset($cols[$idx]) ? trim($cols[$idx]) : ''; $idx++;
                }
            }

            // choose the exam number keys that might be present (header-mapped or fallback)
            $exam_key_candidates = array('exam_number','exam_no','exam','examnum','exam_no.');
            $exam = '';
            foreach ($exam_key_candidates as $k) {
                if (!empty($assoc[$k])) { $exam = $assoc[$k]; break; }
            }
            $exam = preg_replace('/\D/','', $exam ); // keep digits only

            if ( empty($exam) ) { $skipped++; continue; }

            if ($dryrun) {
                // dryrun: skip DB writes
                $skipped++;
                continue;
            }

            // Build insert array matching the DB columns we created earlier
            $insert = array(
                'province_name' => isset($assoc['province']) ? sanitize_text_field($assoc['province']) : '',
                'emis_number' => isset($assoc['center_code']) ? sanitize_text_field($assoc['center_code']) : '',
                'center_name' => isset($assoc['center_name']) ? sanitize_text_field($assoc['center_name']) : '',
                'exam_number' => $exam,
                'type_of_achievement' => isset($assoc['achievement']) ? sanitize_text_field($assoc['achievement']) : '',
                'province' => isset($assoc['province']) ? sanitize_text_field($assoc['province']) : '',
                'center_code' => isset($assoc['center_code']) ? sanitize_text_field($assoc['center_code']) : '',
                'center_letter' => isset($assoc['center_letter']) ? sanitize_text_field($assoc['center_letter']) : '',
                'flag' => isset($assoc['flag']) ? sanitize_text_field($assoc['flag']) : '',
                'achievement' => isset($assoc['achievement']) ? sanitize_text_field($assoc['achievement']) : '',
                'source_file' => basename($file)
            );

            for ($i=1;$i<= $this->max_subjects;$i++){
                $insert["subject_code{$i}"] = isset($assoc["subject_code{$i}"]) ? sanitize_text_field($assoc["subject_code{$i}"]) : '';
                $insert["subject_name{$i}"] = isset($assoc["subject_name{$i}"]) ? sanitize_text_field($assoc["subject_name{$i}"]) : '';
            }

            // Upsert by exam_number
            $existing = $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$this->table} WHERE exam_number = %s LIMIT 1", $exam ) );
            if ($existing) {
                $where = array('id' => $existing);
                $ok = $wpdb->update( $this->table, $insert, $where );
                if ($ok === false) {
                    // update failed - count as skipped
                    $skipped++;
                } else {
                    $updated++;
                }
            } else {
                $formats = array_fill(0, count($insert), '%s');
                $ok = $wpdb->insert( $this->table, $insert, $formats );
                if ($ok === false) {
                    $skipped++;
                } else {
                    $inserted++;
                }
            }
        }

        fclose($handle);

        // return short summary only to keep logs small
        $log_summary = sprintf("Chunk processed: lines=%d inserted=%d updated=%d skipped=%d", $lines_processed, $inserted, $updated, $skipped);

        wp_send_json_success( array('log_summary' => $log_summary) );
    }
}

new Matric_Importer_V2();