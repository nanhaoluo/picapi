<?php

namespace App\Services\Storage;

/**
 * 存储后端统一接口（参考 Flysystem 设计）
 *
 * 支持 Local / S3 / OSS / COS 等后端。
 * 相比原版新增：exists / get / size / lastModified / putStream / putFile / copy / move
 */
interface StorageInterface
{
    /**
     * 写入文件内容
     * @return string 公开访问 URL
     */
    public function put(string $path, string $content): string;

    /**
     * 通过流写入（适合大文件，避免一次性加载到内存）
     * @param resource $stream
     * @return string 公开访问 URL
     */
    public function putStream(string $path, $stream): string;

    /**
     * 从本地路径写入文件。适合本地存储走 rename/copy 快路径，远程存储可退化为流式上传。
     * @return string 公开访问 URL
     */
    public function putFile(string $path, string $sourcePath): string;

    /**
     * 读取文件内容
     * @return string|false 文件内容，失败返回 false
     */
    public function get(string $path): string|false;

    /**
     * 删除文件
     */
    public function delete(string $path): bool;

    /**
     * 判断文件是否存在
     */
    public function exists(string $path): bool;

    /**
     * 获取文件大小（字节）
     * @return int|false
     */
    public function size(string $path): int|false;

    /**
     * 获取最后修改时间（Unix 时间戳）
     * @return int|false
     */
    public function lastModified(string $path): int|false;

    /**
     * 复制文件
     */
    public function copy(string $from, string $to): bool;

    /**
     * 移动/重命名文件
     */
    public function move(string $from, string $to): bool;

    /**
     * 获取公开访问 URL
     */
    public function url(string $path): string;
}
