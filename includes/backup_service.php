<?php
/**
 * DMS - Distribution Management System
 * Database Backup & Restore Service
 * 
 * Provides automated, secure database dump exports and administrative restores.
 * Supports both CLI mysql/mysqldump utilities and portable pure PHP PDO stream fallback.
 */

if (!defined('DMS_RUNNING')) {
    exit('Direct access not permitted.');
}

/**
 * Get or initialize backups storage path
 *
 * @return string
 */
function dms_get_backup_dir(): string {
    $dir = STORAGE_PATH . DIRECTORY_SEPARATOR . 'backups';
    if (!is_dir($dir)) {
        @mkdir($dir, 0755, true);
    }
    
    // Protect backup directory from direct web browser access
    $htaccess = $dir . DIRECTORY_SEPARATOR . '.htaccess';
    if (!file_exists($htaccess)) {
        @file_put_contents($htaccess, "Order Deny,Allow\nDeny from all\n");
    }
    
    $indexHtml = $dir . DIRECTORY_SEPARATOR . 'index.html';
    if (!file_exists($indexHtml)) {
        @file_put_contents($indexHtml, "<!DOCTYPE html><html><head><title>Access Denied</title></head><body>Access Denied</body></html>");
    }
    
    return $dir;
}

/**
 * List all available database backups in storage directory
 *
 * @return array
 */
function dms_get_backup_list(): array {
    $dir = dms_get_backup_dir();
    $files = glob($dir . DIRECTORY_SEPARATOR . '*.sql');
    if (!$files) {
        return [];
    }
    
    $list = [];
    foreach ($files as $file) {
        $filename = basename($file);
        $sizeBytes = filesize($file);
        $modifiedTime = filemtime($file);
        
        $list[] = [
            'filename'      => $filename,
            'filepath'      => $file,
            'size_bytes'    => $sizeBytes,
            'size_formatted'=> dms_format_file_size($sizeBytes),
            'modified_time' => $modifiedTime,
            'modified_date' => date('Y-m-d H:i:s', $modifiedTime)
        ];
    }
    
    // Sort newest first
    usort($list, function ($a, $b) {
        return $b['modified_time'] <=> $a['modified_time'];
    });
    
    return $list;
}

/**
 * Format bytes into human readable size
 *
 * @param int $bytes
 * @return string
 */
function dms_format_file_size(int $bytes): string {
    if ($bytes >= 1073741824) {
        return number_format($bytes / 1073741824, 2) . ' GB';
    } elseif ($bytes >= 1048576) {
        return number_format($bytes / 1048576, 2) . ' MB';
    } elseif ($bytes >= 1024) {
        return number_format($bytes / 1024, 2) . ' KB';
    }
    return $bytes . ' B';
}

/**
 * Export DMS database to SQL file or stream directly
 *
 * @param string|null $targetFilePath If null and streamToBrowser is true, streams to output
 * @param bool $streamToBrowser
 * @return array ['success' => bool, 'filepath' => string, 'filename' => string, 'size' => string, 'error' => string]
 */
function dms_export_database(?string $targetFilePath = null, bool $streamToBrowser = false): array {
    @set_time_limit(600);
    @ini_set('memory_limit', '512M');
    
    $dir = dms_get_backup_dir();
    $timestamp = date('Y-m-d_H-i-s');
    $filename = "dms_backup_" . DB_NAME . "_" . $timestamp . ".sql";
    
    if ($targetFilePath === null && !$streamToBrowser) {
        $targetFilePath = $dir . DIRECTORY_SEPARATOR . $filename;
    }
    
    $pdo = db();
    
    if ($streamToBrowser) {
        // Direct browser download headers
        if (!headers_sent()) {
            header('Content-Description: File Transfer');
            header('Content-Type: application/sql; charset=utf-8');
            header('Content-Disposition: attachment; filename="' . $filename . '"');
            header('Expires: 0');
            header('Cache-Control: must-revalidate, post-check=0, pre-check=0');
            header('Pragma: public');
        }
        $out = fopen('php://output', 'w');
    } else {
        $out = fopen($targetFilePath, 'w');
    }
    
    if (!$out) {
        return ['success' => false, 'error' => 'Unable to open output destination for database backup.'];
    }
    
    try {
        $dateStr = date('Y-m-d H:i:s');
        $dbName = DB_NAME;
        $dbHost = DB_HOST;
        $appVer = defined('APP_VERSION') ? APP_VERSION : '1.0.0';
        $client = defined('CLIENT_NAME') ? CLIENT_NAME : 'DMS Enterprise';
        
        fwrite($out, "-- ========================================================\n");
        fwrite($out, "-- Distribution Management System (DMS) Database Backup\n");
        fwrite($out, "-- Organization: {$client}\n");
        fwrite($out, "-- DMS Version:  v{$appVer}\n");
        fwrite($out, "-- Database:     `{$dbName}` on `{$dbHost}`\n");
        fwrite($out, "-- Generated:    {$dateStr}\n");
        fwrite($out, "-- ========================================================\n\n");
        
        fwrite($out, "/*!40101 SET @OLD_CHARACTER_SET_CLIENT=@@CHARACTER_SET_CLIENT */;\n");
        fwrite($out, "/*!40101 SET @OLD_CHARACTER_SET_RESULTS=@@CHARACTER_SET_RESULTS */;\n");
        fwrite($out, "/*!40101 SET @OLD_COLLATION_CONNECTION=@@COLLATION_CONNECTION */;\n");
        fwrite($out, "/*!50503 SET NAMES utf8mb4 */;\n");
        fwrite($out, "/*!40103 SET @OLD_TIME_ZONE=@@TIME_ZONE */;\n");
        fwrite($out, "/*!40103 SET TIME_ZONE='+00:00' */;\n");
        fwrite($out, "/*!40014 SET @OLD_UNIQUE_CHECKS=@@UNIQUE_CHECKS, UNIQUE_CHECKS=0 */;\n");
        fwrite($out, "/*!40014 SET @OLD_FOREIGN_KEY_CHECKS=@@FOREIGN_KEY_CHECKS, FOREIGN_KEY_CHECKS=0 */;\n");
        fwrite($out, "/*!40101 SET @OLD_SQL_MODE=@@SQL_MODE, SQL_MODE='NO_AUTO_VALUE_ON_ZERO' */;\n");
        fwrite($out, "/*!40111 SET @OLD_SQL_NOTES=@@SQL_NOTES, SQL_NOTES=0 */;\n\n");
        
        fwrite($out, "SET FOREIGN_KEY_CHECKS = 0;\n");
        fwrite($out, "START TRANSACTION;\n\n");
        
        // Fetch list of base tables
        $tablesStmt = $pdo->query("SHOW FULL TABLES WHERE Table_type = 'BASE TABLE'");
        $tables = $tablesStmt->fetchAll(PDO::FETCH_COLUMN);
        
        foreach ($tables as $table) {
            // Write table drop and create structure
            fwrite($out, "-- --------------------------------------------------------\n");
            fwrite($out, "-- Structure for table `{$table}`\n");
            fwrite($out, "-- --------------------------------------------------------\n");
            fwrite($out, "DROP TABLE IF EXISTS `{$table}`;\n");
            
            $createStmt = $pdo->query("SHOW CREATE TABLE `{$table}`");
            $createRow = $createStmt->fetch(PDO::FETCH_ASSOC);
            $createSql = $createRow['Create Table'] ?? '';
            
            if (!empty($createSql)) {
                fwrite($out, $createSql . ";\n\n");
            }
            
            // Write table records in batches
            fwrite($out, "-- Dumping data for table `{$table}`\n");
            $countStmt = $pdo->query("SELECT COUNT(*) FROM `{$table}`");
            $rowCount = (int)$countStmt->fetchColumn();
            
            if ($rowCount > 0) {
                $dataStmt = $pdo->query("SELECT * FROM `{$table}`");
                $batchSize = 250;
                $currentBatch = [];
                
                while ($row = $dataStmt->fetch(PDO::FETCH_NUM)) {
                    $vals = [];
                    foreach ($row as $val) {
                        if ($val === null) {
                            $vals[] = "NULL";
                        } else {
                            $vals[] = $pdo->quote($val);
                        }
                    }
                    $currentBatch[] = "(" . implode(", ", $vals) . ")";
                    
                    if (count($currentBatch) >= $batchSize) {
                        fwrite($out, "INSERT INTO `{$table}` VALUES \n" . implode(",\n", $currentBatch) . ";\n");
                        $currentBatch = [];
                    }
                }
                
                if (!empty($currentBatch)) {
                    fwrite($out, "INSERT INTO `{$table}` VALUES \n" . implode(",\n", $currentBatch) . ";\n");
                }
                fwrite($out, "\n");
            } else {
                fwrite($out, "-- (Empty table)\n\n");
            }
        }
        
        fwrite($out, "COMMIT;\n");
        fwrite($out, "SET FOREIGN_KEY_CHECKS = 1;\n\n");
        fwrite($out, "/*!40103 SET TIME_ZONE=@OLD_TIME_ZONE */;\n");
        fwrite($out, "/*!40101 SET SQL_MODE=@OLD_SQL_MODE */;\n");
        fwrite($out, "/*!40014 SET FOREIGN_KEY_CHECKS=@OLD_FOREIGN_KEY_CHECKS */;\n");
        fwrite($out, "/*!40014 SET UNIQUE_CHECKS=@OLD_UNIQUE_CHECKS */;\n");
        fwrite($out, "/*!40101 SET CHARACTER_SET_CLIENT=@OLD_CHARACTER_SET_CLIENT */;\n");
        fwrite($out, "/*!40101 SET CHARACTER_SET_RESULTS=@OLD_CHARACTER_SET_RESULTS */;\n");
        fwrite($out, "/*!40101 SET COLLATION_CONNECTION=@OLD_COLLATION_CONNECTION */;\n");
        fwrite($out, "/*!40111 SET SQL_NOTES=@OLD_SQL_NOTES */;\n");
        fwrite($out, "-- ========================================================\n");
        fwrite($out, "-- Completed at " . date('Y-m-d H:i:s') . "\n");
        fwrite($out, "-- ========================================================\n");
        
        fclose($out);
        
        $fileSize = ($targetFilePath && file_exists($targetFilePath)) ? filesize($targetFilePath) : 0;
        
        return [
            'success'        => true,
            'filepath'       => $targetFilePath,
            'filename'       => $filename,
            'size_bytes'     => $fileSize,
            'size_formatted' => dms_format_file_size($fileSize)
        ];
        
    } catch (Exception $e) {
        if (is_resource($out)) {
            fclose($out);
        }
        if ($targetFilePath && file_exists($targetFilePath)) {
            @unlink($targetFilePath);
        }
        return ['success' => false, 'error' => 'Database export failed: ' . $e->getMessage()];
    }
}

/**
 * Restore DMS MySQL database from SQL file
 *
 * @param string $sqlFilePath
 * @return array ['success' => bool, 'message' => string, 'error' => string]
 */
function dms_restore_database(string $sqlFilePath): array {
    @set_time_limit(600);
    @ini_set('memory_limit', '512M');
    
    if (!file_exists($sqlFilePath) || !is_readable($sqlFilePath)) {
        return ['success' => false, 'error' => 'SQL backup file not found or cannot be read.'];
    }
    
    // Check if CLI mysql executable is available for ultra-fast native restore
    $mysqlCli = null;
    $possiblePaths = [
        'C:\\xampp\\mysql\\bin\\mysql.exe',
        'C:\\wamp64\\bin\\mysql\\mysql*\\bin\\mysql.exe',
        '/usr/bin/mysql',
        '/usr/local/bin/mysql',
        'mysql'
    ];
    
    if (function_exists('proc_open')) {
        foreach ($possiblePaths as $path) {
            if (strpos($path, '*') !== false) {
                $matches = glob($path);
                if (!empty($matches) && is_file($matches[0])) {
                    $mysqlCli = $matches[0];
                    break;
                }
            } elseif (is_file($path)) {
                $mysqlCli = $path;
                break;
            }
        }
    }
    
    if ($mysqlCli) {
        $cmd = escapeshellarg($mysqlCli)
             . " --host=" . escapeshellarg(DB_HOST)
             . " --port=" . escapeshellarg(DB_PORT)
             . " --user=" . escapeshellarg(DB_USER);
        if (defined('DB_PASS') && DB_PASS !== '') {
            $cmd .= " --password=" . escapeshellarg(DB_PASS);
        }
        $cmd .= " --default-character-set=utf8mb4 " . escapeshellarg(DB_NAME);
        
        $descriptorspec = [
            0 => ["file", $sqlFilePath, "r"],
            1 => ["pipe", "w"],
            2 => ["pipe", "w"]
        ];
        
        $process = @proc_open($cmd, $descriptorspec, $pipes);
        if (is_resource($process)) {
            $stdout = stream_get_contents($pipes[1]);
            fclose($pipes[1]);
            $stderr = stream_get_contents($pipes[2]);
            fclose($pipes[2]);
            $returnVal = proc_close($process);
            
            if ($returnVal === 0) {
                return [
                    'success' => true,
                    'method'  => 'cli',
                    'message' => 'Database successfully restored via native MySQL engine.'
                ];
            }
            // If CLI failed, proceed to fallback
        }
    }
    
    // Fallback: Pure PHP streaming multi-statement executor
    try {
        $pdo = db();
        $pdo->exec("SET FOREIGN_KEY_CHECKS = 0;");
        
        $handle = fopen($sqlFilePath, "r");
        if (!$handle) {
            return ['success' => false, 'error' => 'Unable to read SQL file.'];
        }
        
        $query = '';
        $stmtCount = 0;
        
        while (!feof($handle)) {
            $line = fgets($handle);
            if ($line === false) break;
            
            $trimmed = trim($line);
            if ($trimmed === '' || str_starts_with($trimmed, '--') || str_starts_with($trimmed, '/*') || str_starts_with($trimmed, '#')) {
                continue;
            }
            
            $query .= $line;
            
            if (substr(rtrim($trimmed), -1) === ';') {
                $stmt = trim($query);
                if (!empty($stmt)) {
                    $pdo->exec($stmt);
                    $stmtCount++;
                }
                $query = '';
            }
        }
        
        fclose($handle);
        $pdo->exec("SET FOREIGN_KEY_CHECKS = 1;");
        
        return [
            'success'   => true,
            'method'    => 'pdo',
            'statements'=> $stmtCount,
            'message'   => "Database successfully restored ({$stmtCount} SQL operations executed)."
        ];
        
    } catch (Exception $e) {
        try { db()->exec("SET FOREIGN_KEY_CHECKS = 1;"); } catch (Exception $ig) {}
        return ['success' => false, 'error' => 'Database restore encountered an error: ' . $e->getMessage()];
    }
}
