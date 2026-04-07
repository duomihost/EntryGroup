<?php

namespace Plugin\EntryGroup\Services;

use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Log;

class BackupService
{
    private EntryGroupService $service;
    private const BACKUP_DIR = 'backups/entry_group';

    public function __construct(EntryGroupService $service)
    {
        $this->service = $service;
    }

    /**
     * 备份所有手动分配记录到文件
     */
    public function backupToFile(): string
    {
        $data = $this->service->exportManualAssignments();
        
        $filename = 'entry_group_backup_' . date('Y-m-d_His') . '.json';
        $path = self::BACKUP_DIR . '/' . $filename;
        
        // 确保目录存在
        $dir = dirname(storage_path('app/' . $path));
        if (!is_dir($dir)) {
            mkdir($dir, 0755, true);
        }
        
        Storage::disk('local')->put($path, json_encode([
            'version' => '1.0.0',
            'backup_time' => date('Y-m-d H:i:s'),
            'backup_timestamp' => time(),
            'total_records' => count($data),
            'data' => $data
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
        
        return $path;
    }

    /**
     * 从文件恢复
     */
    public function restoreFromFile(string $path): array
    {
        if (!Storage::disk('local')->exists($path)) {
            throw new \Exception('备份文件不存在: ' . $path);
        }

        $content = Storage::disk('local')->get($path);
        $backup = json_decode($content, true);

        if (!is_array($backup)) {
            throw new \Exception('备份文件格式错误');
        }

        $data = $backup['data'] ?? $backup; // 兼容旧格式
        if (!is_array($data)) {
            throw new \Exception('备份数据格式错误');
        }

        $result = [
            'total' => count($data),
            'success' => 0,
            'failed' => 0,
            'errors' => []
        ];

        foreach ($data as $record) {
            try {
                $this->service->assignUserToDomain(
                    $record['user_id'],
                    $record['domain'],
                    $record['assigned_by'] ?? 0,
                    $record['note'] ?? null
                );
                $result['success']++;
            } catch (\Exception $e) {
                $result['failed']++;
                $result['errors'][] = [
                    'user_id' => $record['user_id'],
                    'error' => $e->getMessage()
                ];
                
                Log::warning('EntryGroup: Failed to restore record', [
                    'user_id' => $record['user_id'],
                    'error' => $e->getMessage()
                ]);
            }
        }

        return $result;
    }

    /**
     * 列出所有备份
     */
    public function listBackups(): array
    {
        $files = Storage::disk('local')->files(self::BACKUP_DIR);
        
        $backups = array_map(function ($file) {
            $fullPath = storage_path('app/' . $file);
            return [
                'path' => $file,
                'name' => basename($file),
                'size' => Storage::disk('local')->size($file),
                'size_human' => $this->formatBytes(Storage::disk('local')->size($file)),
                'time' => Storage::disk('local')->lastModified($file),
                'time_human' => date('Y-m-d H:i:s', Storage::disk('local')->lastModified($file))
            ];
        }, $files);

        // 按时间倒序排列
        usort($backups, function ($a, $b) {
            return $b['time'] - $a['time'];
        });

        return $backups;
    }

    /**
     * 清理旧备份
     */
    public function cleanOldBackups(int $retentionDays): int
    {
        if ($retentionDays <= 0) {
            return 0;
        }

        $files = Storage::disk('local')->files(self::BACKUP_DIR);
        $cutoff = time() - ($retentionDays * 86400);
        $deleted = 0;

        foreach ($files as $file) {
            $lastModified = Storage::disk('local')->lastModified($file);
            if ($lastModified < $cutoff) {
                Storage::disk('local')->delete($file);
                $deleted++;
                
                Log::info('EntryGroup: Deleted old backup', [
                    'file' => $file,
                    'age_days' => floor((time() - $lastModified) / 86400)
                ]);
            }
        }

        return $deleted;
    }

    /**
     * 删除指定备份
     */
    public function deleteBackup(string $path): bool
    {
        if (!Storage::disk('local')->exists($path)) {
            throw new \Exception('备份文件不存在');
        }

        Storage::disk('local')->delete($path);
        
        Log::info('EntryGroup: Backup deleted', ['path' => $path]);
        
        return true;
    }

    /**
     * 格式化字节大小
     */
    private function formatBytes(int $bytes): string
    {
        $units = ['B', 'KB', 'MB', 'GB'];
        $power = $bytes > 0 ? floor(log($bytes, 1024)) : 0;
        return number_format($bytes / pow(1024, $power), 2) . ' ' . $units[$power];
    }
}

