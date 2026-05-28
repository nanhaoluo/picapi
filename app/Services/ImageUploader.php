<?php

namespace App\Services;

use App\Core\Logger;
use App\Models\User;
use App\Models\Image;
use App\Services\TaskQueue;
use App\Services\LowMemoryImageProcessor;
use App\Services\Storage\LocalStorageAdapter;
use App\Services\Storage\StorageInterface;
use App\Services\Storage\S3StorageAdapter;
use App\Services\Storage\OSSStorageAdapter;
use App\Services\Storage\COSStorageAdapter;
use App\Services\RemoteUrlGuard;

/**
 * 閸ュ墽澧栨稉濠佺炊閺堝秴�?
 * 鐠愮喕鐭楅幍鈧張澶婃禈閻楀洣绗傛导鐘垫祲閸忓磭娈戦幙宥勭稊閿涘苯瀵橀幏顒婄窗
 * - 閺傚洣娆㈡稉濠佺�?
 * - URL娑撳娴?
 * - ZIP閹靛綊鍣虹€电厧�?
 * - 301鐠哄疇娴嗛柧鐐�?
 * - WebP鏉烆剚宕?
 * - 缂傗晝鏆愰崶鍓ф晸�?
 * - 閸樺鍣稿Λ鈧ù?
 * 
 * 闁藉牆顕担搴″敶鐎涙ɑ婀囬崝鈥虫�?2GB)娴兼ê�?
 */
class ImageUploader
{
    private ImageCompressor $compressor;
    private StorageInterface $storage;
    private User $userModel;
    private Image $imageModel;
    private string $tempDir;
    private string $uploadBaseDir;
    private ?string $memoryLimit;
    
    // 缁岀儤鏋冩禒鍓佹畱SHA256閸濆牆绗囬崐?
    const EMPTY_FILE_HASH = 'e3b0c44298fc1c149afbf4c8996fb92427ae41e4649b934ca495991b7852b855';
    
    // 閺€顖涘瘮閻ㄥ嚜IME缁鐎?
    const ALLOWED_MIMES = ['image/jpeg', 'image/png', 'image/gif', 'image/webp'];
    
    // MIME缁鐎烽崚鐗堝⒖鐏炴洖鎮曢惃鍕Ё鐏?
    const MIME_TO_EXT = [
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
        'image/gif' => 'gif',
        'image/webp' => 'webp'
    ];
    
    // 娴ｅ骸鍞寸€涙ɑ膩瀵繘妲囬崐?
    const LOW_MEMORY_THRESHOLD = 5 * 1024 * 1024; // 5MB娴犮儰绗傞弬鍥︽娴ｈ法鏁ゆ担搴″敶鐎涙ɑ膩�?
    
    // 閸氬骸褰撮梼鐔峰灙閸樺缂夐梼鍫濃偓?
    const QUEUE_COMPRESS_THRESHOLD = 500 * 1024; // 500KB娴犮儰绗傞弨鎯у弳閸氬骸褰撮梼鐔峰�?
    
    public function __construct(?StorageInterface $storage = null, ?User $userModel = null, ?Image $imageModel = null)
    {
        $this->compressor = new ImageCompressor();
        $this->userModel = $userModel ?? new User();
        $this->imageModel = $imageModel ?? new Image();
        $this->uploadBaseDir = __DIR__ . '/../../public/uploads';
        
        $configFile = __DIR__ . '/../../storage/config.php';
        $config = file_exists($configFile) ? require $configFile : [];

        if ($storage) {
            $this->storage = $storage;
        } else {
            $storageConfig = $config['storage'] ?? ['driver' => 'local'];
            switch ($storageConfig['driver'] ?? 'local') {
                case 's3':
                    $this->storage = new S3StorageAdapter($storageConfig['s3'] ?? []);
                    break;
                case 'oss':
                    $this->storage = new OSSStorageAdapter($storageConfig['oss'] ?? []);
                    break;
                case 'cos':
                    $this->storage = new COSStorageAdapter($storageConfig['cos'] ?? []);
                    break;
                case 'local':
                default:
                    $this->storage = new LocalStorageAdapter(
                        __DIR__ . '/../../public/uploads', 
                        '/uploads'
                    );
                    break;
            }
        }
        
        $this->tempDir = __DIR__ . '/../../public/temp';
        $this->memoryLimit = null;
        if (is_array($config)) {
            $memoryLimit = $config['memory_limit'] ?? null;
            if (is_string($memoryLimit) && $memoryLimit !== '') {
                $this->memoryLimit = $memoryLimit;
                @ini_set('memory_limit', $memoryLimit);
            }
        }
    }
    
    /**
     * 婢跺嫮鎮婇崡鏇熸瀮娴犳湹绗傛�?
     * 
     * @param array $file 娑撳﹣绱堕弬鍥︽娣団剝浼呴�?_FILES閺嶇厧绱￠敍?
     * @param int $userId 閻劍鍩汭D
     * @param string|null $manualType 閹靛濮╅幐鍥х暰缁鐎烽敍鍧/mobile閿涘绱漬ull閸掓瑨鍤滈崝銊ュ灲閺?
     * @param bool $clientCompressed 閺勵垰鎯佸鎻掓躬鐎广垺鍩涚粩顖氬竾�?
     * @param int|null $categoryId 閸掑棛琚獻D
     * @return array 娑撳﹣绱剁紒鎾寸�?
     */
    public function uploadSingleFile(array $file, int $userId, ?string $manualType = null, bool $clientCompressed = false, ?int $categoryId = null): array
    {
        try {
            // 妤犲矁鐦夐弬鍥︽�?
            if ($file['error'] !== UPLOAD_ERR_OK) {
                return ['success' => false, 'error' => 'Invalid ZIP upload'];
            }
            
            $filePath = $file['tmp_name'];
            $originalName = $file['name'];
            $fileSize = filesize($filePath);
            
            // 鐎广垺鍩涚粩顖氬嚒閸樺缂夐惃鍕瀮娴犺绱濋弨鎯ь啍閺堝秴濮熼崳銊ь伂濡偓�?
            if ($clientCompressed) {
                Logger::info("鐎广垺鍩涚粩顖氬嚒閸樺缂夐敍宀冪儲鏉╁洦婀囬崝鈥虫珤閸樺�? $originalName, 婢堆冪毈: " . round($fileSize/1024, 2) . "KB");
            }
            
            // 婢堆勬瀮娴犺埖顥呴弻銉礄鐎广垺鍩涚粩顖氬嚒閸樺缂夐惃鍕瀮娴犺埖鏂佺€逛粙妾洪崚璁圭礆
            $threshold = $clientCompressed ? (self::LOW_MEMORY_THRESHOLD * 2) : self::LOW_MEMORY_THRESHOLD;
            if ($fileSize > $threshold) {
                $check = LowMemoryImageProcessor::canProcess($filePath);
                if (!$check['can_process']) {
                    Logger::warning("閺傚洣娆㈡潻鍥с亣閺冪姵纭舵径鍕�? " . $check['reason']);
                    return ['success' => false, 'error' => 'Image is too large, compress it and try again', 'details' => $check['reason']];
                }
            }
            
            return $this->processImageFile($filePath, $originalName, $userId, $manualType, null, $clientCompressed, $categoryId);
            
        } catch (\Throwable $e) {
            Logger::error('閸楁洘鏋冩禒鏈电瑐娴肩姴銇戠�? ' . $e->getMessage());
            // 瀵搫鍩楅崹鍐ㄦ簢閸ョ偞�?
            gc_collect_cycles();
            return ['success' => false, 'error' => '娑撳﹣绱舵径杈Е', 'details' => $e->getMessage()];
        }
    }
    
    /**
     * 婢跺嫮鎮婃径姘瀮娴犳湹绗傛�?
     * 
     * @param array $files 婢舵碍鏋冩禒鏈电瑐娴肩姳淇婇幁顖ょ礄$_FILES閺嶇厧绱￠敍?
     * @param int $userId 閻劍鍩汭D
     * @param string|null $manualType 閹靛濮╅幐鍥х暰缁鐎烽敍鍧/mobile閿涘绱漬ull閸掓瑨鍤滈崝銊ュ灲閺?
     * @param int|null $categoryId 閸掑棛琚獻D
     * @return array 娑撳﹣绱剁紒鎾寸亯閿涘苯瀵橀崥顐ｅ閺堝鏋冩禒鍓佹畱婢跺嫮鎮婄紒鎾寸亯
     */
    public function uploadMultipleFiles(array $files, int $userId, ?string $manualType = null, ?int $categoryId = null): array
    {
        $results = [];
        $count = count($files['name']);
        
        for ($i = 0; $i < $count; $i++) {
            $file = [
                'tmp_name' => $files['tmp_name'][$i],
                'name' => $files['name'][$i],
                'error' => $files['error'][$i]
            ];
            
            $results[] = $this->uploadSingleFile($file, $userId, $manualType, false, $categoryId);
        }
        
        return ['success' => true, 'images' => $results];
    }

    /**
     * Check storage quota against the user's own storage_quota field.
     */
    private function checkStorageQuota(int $userId, int $incomingBytes): array
    {
        return $this->userModel->checkQuota($userId, $incomingBytes);
    }
        /**
     * 婢跺嫮鎮奤RL娑撳﹣绱?
     * 
     * 娴犲氦绻欑粙濠綬L娑撳娴囬崶鍓у楠炴湹绗傛导?
     * 
     * @param string $url 閸ュ墽澧朥RL
     * @param int $userId 閻劍鍩汭D
     * @param string|null $manualType 閹靛濮╅幐鍥х暰缁鐎烽敍鍧/mobile閿涘绱漬ull閸掓瑨鍤滈崝銊ュ灲閺?
     * @param string|null $taskId 娴犺濮烮D閿涘瞼鏁ゆ禍搴ょ闊亙绗呮潪鍊熺箻鎼?
     * @param int|null $categoryId 閸掑棛琚獻D
     * @return array 娑撳﹣绱剁紒鎾寸�?
     */
    public function uploadFromUrl(string $url, int $userId, ?string $manualType = null, ?string $taskId = null, ?int $categoryId = null): array
    {
        try {
            $resolvedIp = null;
            if (!RemoteUrlGuard::validate($url, $resolvedIp)) {
                return ['success' => false, 'error' => '閺冪姵鏅ラ幋鏍︾瑝鐎瑰鍙忛�?URL', 'details' => $url];
            }
            
            $taskId = $taskId ?? (string)(time() . rand(1000, 9999));
            
            // 娑撳娴囬弬鍥︽閿涘牅绱堕崗銉ㄐ掗弸鎰煂閻?IP 闂冨弶顒?DNS rebinding�?
            $downloadResult = $this->downloadUrlToTemp($url, $taskId, $resolvedIp);
            if (!$downloadResult['success']) {
                return ['success' => false, 'error' => 'Unable to download image', 'details' => $downloadResult['error']];
            }
            
            $result = $this->processImageFile(
                $downloadResult['path'],
                $downloadResult['original_name'],
                $userId,
                $manualType,
                $downloadResult['mime'],
                false,
                $categoryId
            );
            
            // 濞撳懐鎮婃稉瀛樻閺傚洣�?
            if (file_exists($downloadResult['path'])) {
                @unlink($downloadResult['path']);
            }
            
            return $result;
            
        } catch (\Throwable $e) {
            Logger::error('URL娑撳﹣绱舵径杈Е: ' . $e->getMessage());
            return ['success' => false, 'error' => '娑撳﹣绱舵径杈Е', 'details' => $e->getMessage()];
        }
    }

    /**
     * 婢跺嫮鎮?01鐠哄疇娴嗛柧鐐�?
     * 
     * @param string $url 鐠哄疇娴嗛惄顔界垼URL
     * @param int $userId 閻劍鍩汭D
     * @param string|null $manualType 閹靛濮╅幐鍥х暰缁鐎烽敍鍧/mobile閿涘绱漬ull閸掓瑩绮拋顦朿
     * @return array 閸掓稑缂撶紒鎾寸�?
     */
    public function create301Redirect(string $url, int $userId, ?string $manualType = null): array
    {
        try {
            if (!filter_var($url, FILTER_VALIDATE_URL)) {
                return ['success' => false, 'error' => '閺冪姵鏅ラ惃?URL'];
            }
            
            // Security: Prevent redirect to internal/private IPs
            if (!RemoteUrlGuard::validate($url)) {
                 return ['success' => false, 'error' => 'URL resolves to an unsafe address'];
            }
            
            $user = $this->userModel->findById($userId);
            if (!$user) {
                return ['success' => false, 'error' => 'User not found'];
            }
            
            $username = $user['username'];
            if (!preg_match('/^[a-zA-Z0-9_\-]+$/', $username)) {
                return ['success' => false, 'error' => 'Invalid username'];
            }
            $hash = hash('sha256', $url . microtime());
            $type = $manualType && in_array($manualType, ['pc', 'mobile']) ? $manualType : 'pc';
            
            $created = $this->imageModel->createRedirect($userId, $type, $hash, $url);
            if (!$created) {
                return ['success' => false, 'error' => '閸掓稑缂撴径杈Е'];
            }
            
            return [
                'success' => true,
                'message' => 'Redirect created successfully',
                'data' => [
                    'hash' => $hash,
                    'url' => $url,
                    'type' => $type
                ]
            ];
            
        } catch (\Throwable $e) {
            Logger::error('301鐠哄疇娴嗛崚娑樼紦婢惰精�? ' . $e->getMessage());
            return ['success' => false, 'error' => '閸掓稑缂撴径杈Е', 'details' => $e->getMessage()];
        }
    }
    
    /**
     * 婢跺嫮鎮奪IP閹靛綊鍣虹€电厧�?
     * 
     * 娴犲都IP閺傚洣娆㈡稉顓熷絹閸欐牗澧嶉張澶婃禈閻楀洤鑻熼幍褰掑櫤娑撳﹣�?
     * 
     * @param array $file ZIP閺傚洣娆㈡穱鈩冧紖閿?_FILES閺嶇厧绱￠敍?
     * @param int $userId 閻劍鍩汭D
     * @param string|null $manualType 閹靛濮╅幐鍥х暰缁鐎烽敍鍧/mobile閿涘绱漬ull閸掓瑨鍤滈崝銊ュ灲閺?
     * @param int|null $categoryId 閸掑棛琚獻D
     * @return array 鐎电厧鍙嗙紒鎾寸亯閿涘苯瀵橀崥顐㈩嚤閸忋儲鏆熼柌蹇嬧偓浣风秵閸掑棜椴搁悳鍥ㄦ殶闁插繈鈧浇鐑︽潻鍥ㄦ殶闁插繒�?
     */
    public function uploadFromZip(array $file, int $userId, ?string $manualType = null, ?int $categoryId = null): array
    {
        try {
            if (!isset($file['tmp_name']) || $file['error'] !== UPLOAD_ERR_OK) {
                return ['success' => false, 'error' => 'Invalid ZIP upload'];
            }
            
            if (!class_exists('ZipArchive')) {
                Logger::error('閺堝秴濮熼崳銊ょ瑝閺€顖涘瘮 ZipArchive');
                return ['success' => false, 'error' => '閺堝秴濮熼崳銊ょ瑝閺€顖涘瘮 ZipArchive'];
            }
            
            $user = $this->userModel->findById($userId);
            if (!$user) {
                return ['success' => false, 'error' => 'User not found'];
            }
            
            $username = $user['username'];
            if (!preg_match('/^[a-zA-Z0-9_\-]+$/', $username)) {
                return ['success' => false, 'error' => 'Invalid username'];
            }
            $zipPath = $file['tmp_name'];
            
            $zip = new \ZipArchive();
            if ($zip->open($zipPath) !== true) {
                return ['success' => false, 'error' => '閺冪姵纭堕幍鎾崇磻ZIP'];
            }
            
            $imported = 0;
            $lowCount = 0;
            $skipped = 0;
            $results = [];
            
            // Reuse model instances across ZIP entries to reduce overhead
            $imageModel = $this->imageModel;
            
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $entry = $zip->getNameIndex($i);
                if (!$entry || substr($entry, -1) === '/') continue;
                
                $result = $this->processZipEntry($zip, $zipPath, $entry, $userId, $username, $manualType, $categoryId, $imageModel);
                
                if ($result['success']) {
                    $imported++;
                    if (isset($result['is_low_res']) && $result['is_low_res']) {
                        $lowCount++;
                    }
                } else {
                    $skipped++;
                }
                
                $results[] = $result;
                
                // Periodic GC for large archives
                if ($i > 0 && $i % 10 === 0) {
                    gc_collect_cycles();
                }
            }
            
            $zip->close();
            
            return [
                'success' => true,
                'imported' => $imported,
                'low_res_count' => $lowCount,
                'skipped' => $skipped,
                'results' => $results
            ];
            
        } catch (\Throwable $e) {
            Logger::error('ZIP鐎电厧鍙嗘径杈Е: ' . $e->getMessage());
            return ['success' => false, 'error' => 'ZIP鐎电厧鍙嗘径杈Е', 'details' => $e->getMessage()];
        }
    }
    
    /**
     * 婢跺嫮鎮奪IP娑擃厾娈戦崡鏇氶嚋閺傚洣�?
     * 
     * @param \ZipArchive $zip ZIP鐎电钖?
     * @param string $zipPath ZIP閺傚洣娆㈢捄顖氱�?
     * @param string $entry 閺傚洣娆㈤弶锛勬窗閸氬秶�?
     * @param int $userId 閻劍鍩汭D
     * @param string $username 閻劍鍩涢崥?
     * @param string|null $manualType 閹靛濮╅幐鍥х暰缁鐎烽敍鍧/mobile閿涘绱漬ull閸掓瑨鍤滈崝銊ュ灲閺?
     * @param int|null $categoryId 閸掑棛琚獻D
     * @param Image|null $imageModel 婢跺秶鏁ら惃鍑age濡€崇€风€圭偘绶?
     * @return array 婢跺嫮鎮婄紒鎾寸�?
     */
    private function processZipEntry(\ZipArchive $zip, string $zipPath, string $entry, int $userId, string $username, ?string $manualType, ?int $categoryId = null, ?Image $imageModel = null): array
    {
        if ($imageModel === null) {
            $imageModel = $this->imageModel;
        }
        $ext = strtolower(pathinfo($entry, PATHINFO_EXTENSION));
        
        // 妤犲矁鐦夐弬鍥︽缁�?
        if (!in_array($ext, ['jpg', 'jpeg', 'png', 'gif', 'webp'])) {
            $info = @getimagesize("zip://" . $zipPath . "#" . $entry);
            if (!$info) {
                return ['success' => false, 'error' => 'Invalid image file'];
            }
        }
        
        // 閹绘劕褰囬弬鍥︽閸掗澶嶉弮鍓佹窗�?
        $fp = $zip->getStream($entry);
        if (!$fp) {
            return ['success' => false, 'error' => 'Unable to read ZIP entry'];
        }
        
        $tmp = tempnam(sys_get_temp_dir(), 'unz_');
        $out = fopen($tmp, 'wb');
        stream_copy_to_stream($fp, $out);
        fclose($fp);
        fclose($out);
        
        // 妤犲矁鐦夐崶鍓у
        $info = @getimagesize($tmp);
        if (!$info) {
            @unlink($tmp);
            return ['success' => false, 'error' => 'Failed to extract ZIP entry'];
        }
        
        // 妤犲矁鐦夐弬鍥︽闂堢偟�?
        if (!file_exists($tmp)) {
            @unlink($tmp);
            Logger::error("upload: 娑撳瓨妞傞弬鍥︽娑撳秴鐡ㄩ�?$tmp");
            return ['success' => false, 'error' => 'Invalid extracted ZIP entry'];
        }
        
        $tmpSize = @filesize($tmp);
        if ($tmpSize === false || $tmpSize === 0) {
            @unlink($tmp);
            Logger::error("upload: 閺傚洣娆㈡稉铏光敄閹存牗妫ゅ▔鏇″箯閸欐牕銇囩亸?$tmp");
            return ['success' => false, 'error' => 'Invalid extracted ZIP entry'];
        }
        
        // Check user storage quota.
        $quotaCheck = $this->checkStorageQuota($userId, $tmpSize);
        if (!$quotaCheck['allowed']) {
             @unlink($tmp);
             return ['success' => false, 'error' => $quotaCheck['reason']];
        }
        
        // 閼惧嘲褰囬惇鐔风杽MIME缁鐎?
        $realMime = $info['mime'];
        $realExt = self::MIME_TO_EXT[$realMime] ?? null;
        if (!$realExt) {
            @unlink($tmp);
            return ['success' => false, 'error' => 'Unsupported image type'];
        }
        
        // 绾喖鐣剧猾璇茬�?
        $type = $manualType && in_array($manualType, ['pc', 'mobile']) 
            ? $manualType 
            : (($info[0] > $info[1]) ? 'pc' : 'mobile');
        
        // 鐠侊紕鐣婚崫鍫濈�?
        $hash = @hash_file('sha256', $tmp);
        if (empty($hash) || $hash === self::EMPTY_FILE_HASH) {
            @unlink($tmp);
            return ['success' => false, 'error' => 'Invalid image hash', 'hash' => $hash];
        }
        
        // 濡偓閺屻儱骞撻�?
        if ($imageModel->findByHash($hash)) {
            @unlink($tmp);
            return ['success' => false, 'error' => 'Failed to extract ZIP entry'];
        }
        
        // 閸戝棗顦稉濠佺炊閻╊喖�?
        $uploadDir = $this->uploadBaseDir . '/' . $username . '/' . $type;
        $this->ensureDirectoryWritable($uploadDir);
        
        $webpPath = $uploadDir . '/' . $hash . '.webp';
        
        // 鏉烆剚宕叉稉绡bP
        if ($realExt === 'webp') {
            @copy($tmp, $webpPath);
        } else {
            $this->convertToWebP($tmp, $webpPath, $realMime);
        }
        
        @unlink($tmp);
        
        // 閺呴缚鍏橀崢瀣級閿涙艾鐨弬鍥︽閸氬本顒炴径鍕倞閿涘苯銇囬弬鍥︽閺€鎯у弳闂冪喎鍨?
        if (file_exists($webpPath)) {
            clearstatcache(true, $webpPath);
            $fileSize = @filesize($webpPath);
            if ($fileSize === false) {
                Logger::warning("upload: 閺冪姵纭堕懢宄板絿WebP閺傚洣娆㈡径褍鐨?$webpPath");
                $fileSize = 0;
            }
            
            // 鐡掑懓绻冮梼鍫濃偓鑲╂畱閺傚洣娆㈤弨鎯у弳閸氬骸褰撮梼鐔峰灙婢跺嫮鎮婇敍宀勪缉閸忓秹妯嗘繅?
            if ($fileSize > self::QUEUE_COMPRESS_THRESHOLD) {
                $taskQueue = TaskQueue::getInstance();
                $taskQueue->addCompressTask($webpPath, $hash, ['source' => 'upload']);
                Logger::info("婢堆勬瀮娴犺泛濮為崗銉ュ竾缂傗晠妲﹂崚? $hash (" . round($fileSize/1024, 2) . "KB)");
            } else {
                $this->compressor->smartCompress($webpPath);
            }
        }
        
        clearstatcache(true, $webpPath);
        $size = 0;
        if (file_exists($webpPath)) {
            $sizeResult = @filesize($webpPath);
            $size = ($sizeResult !== false) ? $sizeResult : 0;
        }
        
        // 閻㈢喐鍨氱紓鈺冩殣閸?
        $this->ensureDirectoryWritable($this->tempDir);
        $thumbPath = $this->tempDir . '/' . $hash . '.webp';
        if (!file_exists($thumbPath) && file_exists($webpPath)) {
            $this->generateThumbnail($webpPath, $thumbPath, 300);
        }
        
        // 閺佺増宓佹惔鎾存惙娴ｆ粈濞囬悽銊ょ皑閸斺€茬箽閹躲倧绱欓柊宥夘杺閺囧瓨�?+ 閸ュ墽澧栫拋鏉跨秿韫囧懘銆忛崢鐔风摍閹嶇礆
        $db = \App\Core\Database::getInstance()->getConnection();
        $db->beginTransaction();
        try {
            // 閺囧瓨鏌婄€涙ê鍋嶉柊宥夘�?
            $this->userModel->updateStorageUsed($userId, $size);
            
            // 娣囨繂鐡ㄩ崚鐗堟殶閹诡喖�?
            $this->imageModel->create($userId, $type, $hash, $entry, $realMime, $size, $info[0], $info[1], $categoryId);
            
            $db->commit();
        } catch (\Throwable $e) {
            $db->rollBack();
            // 閸ョ偞绮撮弬鍥︽閿涙艾鐨剧拠鏇炲灩闂勩倕鍑℃稉濠佺炊閻ㄥ嫬鐡ㄩ崒銊︽瀮娴?
            if (file_exists($webpPath)) {
                $deleted = @unlink($webpPath);
                if (!$deleted) {
                    Logger::warning('娴滃濮熼崶鐐寸泊閸氬孩绔婚悶鍡楃摠閸屻劍鏋冩禒璺恒亼鐠? ' . $webpPath);
                }
            }
            Logger::error('ZIP閺夛紕娲版禍瀣婢惰精�? ' . $e->getMessage());
            return ['success' => false, 'error' => '娣囨繂鐡ㄦ径杈Е'];
        }
        
        $minSide = min($info[0], $info[1]);
        
        return [
            'success' => true,
            'hash' => $hash,
            'type' => $type,
            'is_low_res' => ($minSide < 480)
        ];
    }

    /**
     * 婢跺嫮鎮婇崶鍓у閺傚洣娆㈤敍鍫熺壋韫囧啯鏌熷▔鏇礆
     * 
     * 鐎瑰本鏆ｉ惃鍕禈閻楀洤顦╅悶鍡樼ウ缁嬪�?
     * 1. 妤犲矁鐦夐悽銊﹀煕閸滃IME缁鐎?
     * 2. 閼惧嘲褰囬崶鍓у娣団剝浼呴獮鍓佲€樼€规氨琚崹瀣剁礄PC/Mobile�?
     * 3. 鏉烆剚宕叉稉绡bP閺嶇厧绱?
     * 4. 閺呴缚鍏橀崢瀣級閿涘牆顓归幋椋庮伂瀹告彃甯囩紓鈺冩畱鐠哄疇绻冮�?
     * 5. 鐠侊紕鐣婚崫鍫濈瑖楠炶埖顥呴弻銉ュ箵�?
     * 6. 娣囨繂鐡ㄩ弬鍥︽閸掓壆娲伴弽鍥╂窗�?
     * 7. 閻㈢喐鍨氱紓鈺冩殣閸?
     * 8. 娣囨繂鐡ㄩ崚鐗堟殶閹诡喖�?
     * 
     * @param string $filePath 閺傚洣娆㈢捄顖氱�?
     * @param string $originalName 閸樼喎顫愰弬鍥︽閸?
     * @param int $userId 閻劍鍩汭D
     * @param string|null $manualType 閹靛濮╅幐鍥х暰缁鐎烽敍鍧/mobile閿涘绱漬ull閸掓瑨鍤滈崝銊ュ灲閺?
     * @param string|null $mimeFromHttp HTTP婢剁繝鑵戦惃鍑狪ME缁鐎?
     * @param bool $clientCompressed 閺勵垰鎯佸鎻掓躬鐎广垺鍩涚粩顖氬竾�?
     * @param int|null $categoryId 閸掑棛琚獻D
     * @return array 婢跺嫮鎮婄紒鎾寸�?
     */
    public function processImageFile(string $filePath, string $originalName, int $userId, ?string $manualType = null, ?string $mimeFromHttp = null, bool $clientCompressed = false, ?int $categoryId = null): array
    {
        try {
            // 閼惧嘲褰囬悽銊﹀煕娣団剝�?
            $user = $this->userModel->findById($userId);
            if (!$user) {
                return ['success' => false, 'error' => 'User not found'];
            }
            $username = $user['username'];
            // Sanitize username to prevent path traversal
            if (!preg_match('/^[a-zA-Z0-9_\-]+$/', $username)) {
                return ['success' => false, 'error' => 'Invalid username'];
            }
            
            // Check user storage quota.
            $tempSize = @filesize($filePath);
            if ($tempSize !== false) {
                 $quotaCheck = $this->checkStorageQuota($userId, $tempSize);
                 if (!$quotaCheck['allowed']) {
                      return ['success' => false, 'error' => $quotaCheck['reason']];
                 }
            }
            
            // 妤犲矁鐦塎IME缁鐎?
            $mime = $this->detectMimeType($filePath, $originalName, $mimeFromHttp);
            if (!in_array($mime, self::ALLOWED_MIMES)) {
                Logger::error('娑撳秵鏁幐浣烘畱閺傚洣娆㈢猾璇茬�? ' . $mime);
                return ['success' => false, 'error' => '娑撳秵鏁幐浣烘畱閺傚洣娆㈢猾璇茬�? ' . $mime, 'details' => $mime];
            }

            // Skip server-side rewrite when the browser already uploaded WebP.
            if (!($clientCompressed && $mime === 'image/webp')) {
                $this->stripExif($filePath, $mime);
            }
            
            // 閼惧嘲褰囬崶鍓у娣団剝浼?
            $imageInfo = @getimagesize($filePath);
            if (!$imageInfo) {
            return ['success' => false, 'error' => 'Failed to extract ZIP entry'];
            }
            
            $width = $imageInfo[0];
            $height = $imageInfo[1];
            
            // 绾喖鐣剧猾璇茬€烽敍鍦�?Mobile�?
            $type = $manualType && in_array($manualType, ['pc', 'mobile']) 
                ? $manualType 
                : (($width > $height) ? 'pc' : 'mobile');
            
            // 鏉烆剚宕叉稉绡bP
            $tempWebP = tempnam(sys_get_temp_dir(), 'webp_');
            $sourceWebPPath = null;

            if ($clientCompressed && $mime === 'image/webp') {
                $sourceWebPPath = $filePath;
                @unlink($tempWebP);
                $tempWebP = $filePath;
            } elseif ($mime === 'image/webp') {
                // WebP閺傚洣娆㈤惄瀛樺复婢跺秴�?
                if (!LowMemoryImageProcessor::streamCopy($filePath, $tempWebP)) {
                    @unlink($tempWebP);
                    Logger::error('WebP閺傚洣娆㈡径宥呭煑婢惰精�? ' . $originalName);
                    return ['success' => false, 'error' => 'WebP copy failed'];
                }
            } else {
                if (!$this->convertToWebP($filePath, $tempWebP, $mime)) {
                    @unlink($tempWebP);
                    Logger::error('WebP鏉烆剚宕叉径杈Е: ' . $originalName);
                    return ['success' => false, 'error' => 'WebP conversion failed'];
                }
            }
            
            // 妤犲矁鐦塛ebP閺傚洣娆?
            if (!file_exists($tempWebP)) {
                @unlink($tempWebP);
                Logger::error('WebP閺傚洣娆㈡稉宥呯摠閸? ' . $originalName);
                return ['success' => false, 'error' => 'WebP output is invalid'];
            }
            
            $webpSize = @filesize($tempWebP);
            if ($webpSize === false || $webpSize === 0) {
                @unlink($tempWebP);
                Logger::error('WebP閺傚洣娆㈡稉铏光敄閹存牗妫ゅ▔鏇″箯閸欐牕銇囩亸? ' . $originalName);
                return ['success' => false, 'error' => 'WebP output is invalid'];
            }
            
            // 閺呴缚鍏橀崢瀣級閿涘牆顓归幋椋庮伂瀹告彃甯囩紓鈺冩畱鐠哄疇绻冮敍宀冨Ν閻焦婀囬崝鈥虫珤鐠у嫭绨�?
            $fileSize = $webpSize;
            $skipCompress = $clientCompressed;
            $queueCompress = false;
            
            if ($skipCompress) {
                Logger::info("鐠哄疇绻冮張宥呭閸ｃ劌甯囩紓鈺嬬礄鐎广垺鍩涚粩顖氬嚒閸樺缂夐�? " . round($fileSize/1024, 2) . "KB");
            } elseif ($fileSize > self::QUEUE_COMPRESS_THRESHOLD) {
                $queueCompress = true;
                Logger::info("婢堆勬瀮娴犺泛娆㈡潻鐔峰竾�? " . round($fileSize/1024, 2) . "KB");
            } else {
                $compressResult = $this->compressor->smartCompress($tempWebP);
                if ($compressResult['success']) {
                    Logger::info("閸樺缂夐幋鎰�? " . ($compressResult['original_size'] ?? '?') . "KB -> " . ($compressResult['new_size'] ?? '?') . "KB");
                }
            }
            
            // 鐠侊紕鐣婚崫鍫濈瑖閿涘牅濞囬悽銊︾ウ瀵繗顓哥粻妤嬬礉娴ｅ骸鍞寸€涙﹫绱?
            $hash = LowMemoryImageProcessor::streamHash($tempWebP);
            if (empty($hash) || $hash === self::EMPTY_FILE_HASH) {
                @unlink($tempWebP);
                Logger::error('Invalid image hash: ' . $originalName . ', hash: ' . $hash);
                return ['success' => false, 'error' => 'Invalid image hash'];
            }
            
            // 濡偓閺屻儱骞撻�?
            $existing = $this->imageModel->findByHash($hash);
            if ($existing) {
                @unlink($tempWebP);
                Logger::info("Duplicate image skipped: " . $hash);
                return [
                    'success' => true,
                    'hash' => $hash,
                    'url' => $this->getServedPath($username, $existing['type'], $hash, $existing['mime_type']),
                    'message' => 'Duplicate image'
                ];
            }
            
            // 閸戝棗顦稉濠佺炊閻╊喖�?
            $relUploadDir = $username . '/' . $type;
            
            $keepOriginal = (int)($user['keep_original'] ?? 0);
            $origRelPath = null;
            
            // 娣囨繂鐡ㄩ崢鐔锋禈闁槒�?
            if ($keepOriginal) {
                $ext = self::MIME_TO_EXT[$mime] ?? 'bin';
                $origFilename = $hash . '.' . $ext;
                $origRelPath = $relUploadDir . '/' . $origFilename;
                
                // 濞翠礁绱℃稉濠佺炊閸樼喎娴橀敍宀勪缉閸忓秴銇囬弬鍥︽閸忋劑鍣虹拠璇插弳閸愬懎鐡?
                $origStream = fopen($filePath, 'rb');
                if ($origStream) {
                    try {
                        $this->storage->putStream($origRelPath, $origStream);
                    } catch (\Throwable $e) {
                        Logger::error("娣囨繂鐡ㄩ崢鐔锋禈婢惰精�? $origRelPath - " . $e->getMessage());
                    } finally {
                        fclose($origStream);
                    }
                }
            }
            
            $targetWebpRel = $relUploadDir . '/' . $hash . '.webp';
            
            try {
                $this->storage->putFile($targetWebpRel, $tempWebP);
            } catch (\Throwable $e) {
                if ($sourceWebPPath === null) {
                    @unlink($tempWebP);
                }
                Logger::error("娣囨繂鐡?WebP 閸掓澘鐡ㄩ崒銊ャ亼鐠? $targetWebpRel - " . $e->getMessage());
                return ['success' => false, 'error' => 'Failed to store image'];
            }

            // Validate stored WebP size.
            $finalSize = $this->storage->size($targetWebpRel);
            if ($finalSize === false && file_exists($tempWebP)) {
                $finalSize = @filesize($tempWebP);
            }
            if ($finalSize === false || $finalSize <= 0) {
                Logger::error("閺冪姵纭堕懢宄板絿閺堚偓�?WebP 婢堆冪毈: $targetWebpRel");
                return ['success' => false, 'error' => 'Failed to store image'];
            }
            if ($sourceWebPPath === null && is_file($tempWebP)) {
                @unlink($tempWebP);
            }
            
            // 閺佺増宓佹惔鎾存惙娴ｆ粈濞囬悽銊ょ皑閸斺€茬箽閹躲倧绱欓柊宥夘杺閺囧瓨�?+ 閸ュ墽澧栫拋鏉跨秿韫囧懘銆忛崢鐔风摍閹嶇礆
            $db = \App\Core\Database::getInstance()->getConnection();
            $db->beginTransaction();
            try {
                // Update Quota
                $this->userModel->updateStorageUsed($userId, $finalSize);
                
                // 娣囨繂鐡ㄩ崚鐗堟殶閹诡喖�?
                $this->imageModel->create($userId, $type, $hash, $originalName, $mime, $finalSize, $width, $height, $categoryId);
                
                $db->commit();
            } catch (\Throwable $e) {
                $db->rollBack();
                // 閸ョ偞绮撮弬鍥︽閿涙艾鐨剧拠鏇炲灩闂勩倕鍑℃稉濠佺炊閻ㄥ嫬鐡ㄩ崒銊︽瀮娴?
                try {
                    $this->storage->delete($targetWebpRel);
                } catch (\Throwable $ignored) {
                    Logger::warning('娴滃濮熼崶鐐寸泊閸氬孩绔婚悶鍡楃摠閸屻劍鏋冩禒璺恒亼鐠? ' . $targetWebpRel);
                }
                // 閸ョ偞绮撮崢鐔锋禈閺傚洣娆㈤敍鍫濐洤閺堝�?
                if ($origRelPath !== null) {
                    try {
                        $this->storage->delete($origRelPath);
                    } catch (\Throwable $ignored) {
                        Logger::warning('娴滃濮熼崶鐐寸泊閸氬孩绔婚悶鍡楀斧閸ョ偓鏋冩禒璺恒亼�? ' . $origRelPath);
                    }
                }
                Logger::error('娑撳﹣绱舵禍瀣婢惰精�? ' . $e->getMessage());
                return ['success' => false, 'error' => '娣囨繂鐡ㄦ径杈Е'];
            }
            
            // Update metadata for original if needed
            if ($keepOriginal) {
                // We need a way to update `has_original` column.
                // Assuming Image model has an update method or we run a raw query.
                // $imageModel->updateHasOriginal($hash, 1); // Placeholder
            }
            
            if ($queueCompress) {
                $taskQueue = TaskQueue::getInstance();
                $taskQueue->addCompressTask($hash, $hash, ['source' => 'upload']); // TaskQueue needs update for storage path
            }
            
            return [
                'success' => true,
                'image' => $this->getServedPath($username, $type, $hash, $mime),
                'hash' => $hash,
                'type' => $type,
                'short_url' => '/i/' . $hash,
                'data' => [
                    'hash' => $hash,
                    'url' => $this->getServedPath($username, $type, $hash, $mime),
                    'short_url' => '/i/' . $hash,
                    'type' => $type
                ]
            ];
            
        } catch (\Throwable $e) {
            Logger::error('婢跺嫮鎮婇崶鍓у閺傚洣娆㈡径杈Е: ' . $e->getMessage());
            return ['success' => false, 'error' => '婢跺嫮鎮婃径杈Е', 'details' => $e->getMessage()];
        }
    }
    
    /**
     * Strip EXIF/Metadata from image
     * 
     * @param string $filePath Path to image file
     * @param string $mime MIME type
     */
    private function stripExif(string $filePath, string $mime): void
    {
        // 1. Try Imagick (Preferred)
        if (extension_loaded('imagick') && class_exists('Imagick')) {
            try {
                $img = new \Imagick($filePath);
                call_user_func([$img, 'stripImage']);
                // For JPEG, try to maintain quality
                if ($mime === 'image/jpeg') {
                    $img->setImageCompressionQuality(100); 
                }
                $img->writeImage($filePath);
                $img->clear();
                $img->destroy();
                Logger::info("Imagick濞撳懘娅嶦XIF閹存劕濮? $filePath");
                return;
               } catch (\Throwable $e) {
                Logger::warning("Imagick濞撳懘娅嶦XIF婢惰精瑙? " . $e->getMessage());
            }
        }
        
        // 2. Try GD (Fallback)
        if (extension_loaded('gd')) {
            $img = null;
            try {
                switch ($mime) {
                    case 'image/jpeg': 
                        $img = @imagecreatefromjpeg($filePath); 
                        break;
                    case 'image/png': 
                        $img = @imagecreatefrompng($filePath); 
                        break;
                    case 'image/gif': 
                        $img = @imagecreatefromgif($filePath); 
                        break;
                    case 'image/webp':
                        $img = @imagecreatefromwebp($filePath);
                        break;
                }
                
                if ($img) {
                    // Save back to file (stripping metadata by re-encoding)
                    switch ($mime) {
                        case 'image/jpeg': 
                            imagejpeg($img, $filePath, 100); 
                            break;
                        case 'image/png': 
                            imagealphablending($img, false);
                            imagesavealpha($img, true);
                            imagepng($img, $filePath, 9); // Max compression (lossless)
                            break;
                        case 'image/gif': 
                            imagegif($img, $filePath); 
                            break;
                        case 'image/webp':
                            imagewebp($img, $filePath, 100);
                            break;
                    }
                    unset($img);
                    Logger::info("GD濞撳懘娅嶦XIF閹存劕濮? $filePath");
                }
               } catch (\Throwable $e) {
                Logger::warning("GD濞撳懘娅嶦XIF婢惰精瑙? " . $e->getMessage());
            }
        }
    }

    /**
     * 濡偓濞村┍IME缁鐎烽敍鍫滅瑝娓氭繆绂唂info閹碘晛鐫嶉敍?
     * 
     * @param string $filePath 閺傚洣娆㈢捄顖氱�?
     * @param string $originalName 閸樼喎顫愰弬鍥︽閸?
     * @param string|null $mimeFromHttp HTTP婢剁繝鑵戦惃鍑狪ME缁鐎?
     * @return string MIME缁鐎?
     */
    private function detectMimeType(string $filePath, string $originalName, ?string $mimeFromHttp = null): string
    {
        return MimeDetector::detect($filePath, $originalName, $mimeFromHttp);
    }

    /**
     * 娑撳娴嘦RL閸掗澶嶉弮鑸垫瀮娴?
     * 
     * 娴ｈ法鏁URL娑撳娴囨潻婊呪柤閸ュ墽澧栭敍灞炬暜閹镐緤绱?
     * - 鏉╂稑瀹崇捄鐔婚嚋
     * - 婢堆冪毈闂勬劕鍩?
     * - 鐡掑懏妞傞幒褍鍩?
     * - SSL妤犲矁鐦?
     * - 閼奉亜濮╅柌宥呯暰閸?
     * 
     * @param string $url 閸ュ墽澧朥RL
     * @param string $taskId 娴犺濮烮D閿涘瞼鏁ゆ禍搴ょ闊亣绻樻惔?
     * @return array 娑撳娴囩紒鎾寸亯閿涘苯瀵橀崥顐″閺冭埖鏋冩禒鎯扮熅瀵板嫨鈧礁甯慨瀣瀮娴犺泛鎮曢妴涓甀ME缁鐎?
     */
    private function downloadUrlToTemp(string $url, string $taskId, ?string $resolvedIp = null): array
    {
        $progressFile = sys_get_temp_dir() . '/dl_progress_' . $taskId . '.json';
        
        try {
            $tmpFile = tempnam(sys_get_temp_dir(), 'url_');
            $fp = @fopen($tmpFile, 'wb');
            if (!$fp) {
                return ['success' => false, 'error' => '閺冪姵纭堕崚娑樼紦娑撳瓨妞傞弬鍥︽'];
            }
            
            if (!function_exists('curl_init')) {
                return ['success' => false, 'error' => 'cURL extension is required for safe remote URL downloads'];
            }

            $ch = curl_init($url);
            // DNS rebinding 闂冨弶濮㈤敍姘祼鐎规俺袙閺嬫劕鍩岄�?IP閿涘矂妲诲銏ｎ嚞濮瑰倹妞?DNS 閸欐ɑ娲块幐鍥ф倻閸愬懐�?
            if ($resolvedIp) {
                $urlParts = parse_url($url);
                $port = $urlParts['port'] ?? (($urlParts['scheme'] ?? 'https') === 'https' ? 443 : 80);
                curl_setopt($ch, CURLOPT_RESOLVE, [$urlParts['host'] . ':' . $port . ':' . $resolvedIp]);
            }
            curl_setopt($ch, CURLOPT_FOLLOWLOCATION, false);
            curl_setopt($ch, CURLOPT_RETURNTRANSFER, false);
            curl_setopt($ch, CURLOPT_TIMEOUT, 120);
            curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 10);
            curl_setopt($ch, CURLOPT_MAXREDIRS, 3);
            curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);
            curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 2);
            curl_setopt($ch, CURLOPT_USERAGENT, 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36');
            
            $mime = null;
            $originalName = basename(parse_url($url, PHP_URL_PATH)) ?: 'downloaded_image';
            $maxSize = \App\Config\Security::MAX_FILE_SIZE;
            $downloaded = 0;
            $lastReport = 0;
            
            curl_setopt($ch, CURLOPT_HEADERFUNCTION, function($ch, $header) use (&$mime, &$originalName) {
                $len = strlen($header);
                if (stripos($header, 'Content-Type:') === 0) {
                    $mime = trim(substr($header, 13));
                    $mime = explode(';', $mime)[0];
                }
                if (stripos($header, 'Content-Disposition:') === 0) {
                    if (preg_match('/filename[^;=\n]*=(([\'"]).*?\2|[^;\n]*)/', $header, $matches)) {
                        $originalName = trim($matches[1], " \t\n\r\0\x0B\"'");
                    }
                }
                return $len;
            });
            
            curl_setopt($ch, CURLOPT_WRITEFUNCTION, function($ch, $data) use ($fp, &$downloaded, $maxSize, $progressFile, &$lastReport) {
                $len = strlen($data);
                $downloaded += $len;
                if ($downloaded > $maxSize) {
                    return 0;
                }
                $written = fwrite($fp, $data);
                if ($written === false) {
                    return 0;
                }
                if ($downloaded - $lastReport >= 262144) {
                    $lastReport = $downloaded;
                    @file_put_contents($progressFile, json_encode([
                        'status' => 'downloading',
                        'downloaded' => $downloaded,
                        'total' => null
                    ]));
                }
                return $len;
            });
            
            $ok = curl_exec($ch);
            $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $error = curl_error($ch);
            unset($ch);
            fclose($fp);
            
            if (!$ok || $httpCode !== 200) {
                @unlink($tmpFile);
                return ['success' => false, 'error' => "HTTP $httpCode: $error"];
            }
            
            if ($downloaded > $maxSize) {
                @unlink($tmpFile);
                return ['success' => false, 'error' => 'Downloaded file is too large'];
            }
            
            if (!file_exists($tmpFile)) {
                @unlink($tmpFile);
                Logger::error("downloadFromUrl: 娑撳娴囬弬鍥︽娑撳秴鐡ㄩ�?$url");
                return ['success' => false, 'error' => 'Download failed'];
            }
            
            $tmpSize = @filesize($tmpFile);
            if ($tmpSize === false || $tmpSize === 0) {
                @unlink($tmpFile);
                Logger::error("downloadFromUrl: 娑撳娴囬崘鍛啇娑撹櫣�?$url");
                return ['success' => false, 'error' => 'Downloaded file is invalid'];
            }
            
            // 閺囧瓨鏌婃潻娑樺�?
            @file_put_contents($progressFile, json_encode([
                'status' => 'complete',
                'downloaded' => $downloaded,
                'total' => $downloaded
            ]));
            
            return [
                'success' => true,
                'path' => $tmpFile,
                'original_name' => $originalName,
                'mime' => $mime
            ];
            
        } catch (\Throwable $e) {
            return ['success' => false, 'error' => $e->getMessage()];
        }
    }

    /**
     * 濡偓閺屻儴绻欑粙濠綬L閺勵垰鎯佺€瑰�?
     * 
     * 鐎瑰鍙忓Λ鈧弻銉�?
     * 1. URL閺嶇厧绱℃宀冪槈
     * 2. 閸楀繗顔呭Λ鈧弻銉礄娴犲懎鍘戠拋绔搕tp/https�?
     * 3. IP閸︽澘娼冨Λ鈧弻銉礄缁備焦顒涢崘鍛秹IP�?
     * 4. DNS鐟欙絾鐎藉Λ鈧弻銉礄缁備焦顒涚憴锝嗙€介崚鏉垮敶缂冩厲P�?
     * 
     * @param string $url URL閸︽澘娼?
     * @return bool 閺勵垰鎯佺€瑰�?
     */

    /**
     * 濡偓閺岊檹P閺勵垰鎯佹稉鍝勫彆缂冩厲P
     * 
     * 閹烘帡娅庨敍?
     * - 缁変焦婀両P�?0.x.x.x, 172.16-31.x.x, 192.168.x.x�?
     * - 娣囨繄鏆€IP�?27.x.x.x, 0.0.0.0缁涘�?
     * 
     * @param string $ip IP閸︽澘娼?
     * @return bool 閺勵垰鎯佹稉鍝勫彆缂冩厲P
     */
    
    /**
     * 鏉烆剚宕叉稉绡bP閺嶇厧绱?
     * 
     * 鏉烆剚宕茬粵鏍殣閿涘牊瀵滄导妯哄帥缁狙嶇礆�?
     * 1. WebP閺傚洣娆㈤惄瀛樺复婢跺秴鍩楅敍鍫濐洤閺嬫粌鐨禍?00KB�?
     * 2. 婢堆勬瀮娴犳湹绱崗鍫滃▏閻⑩暉webp閸涙垝鎶ょ悰宀嬬礄娑撳秴宕伴悽鈮扝P閸愬懎鐡ㄩ敍?
     * 3. 鐏忓繑鏋冩禒鏈靛▏閻⑩剠D�?
     * 4. 娴ｈ法鏁magick
     * 5. 閺堚偓閸氬骸鐨剧拠鏄獁ebp閸涙垝鎶ょ悰?
     * 
     * 閻╊喗鐖ｉ敍姘辨晸閹存劕鐨�?00KB閻ㄥ垑ebP閺傚洣娆?
     * 
     * @param string $source 濠ф劖鏋冩禒鎯扮熅�?
     * @param string $destination 閻╊喗鐖ｉ弬鍥︽鐠侯垰�?
     * @param string $mime 濠ф劖鏋冩禒绂ME缁鐎?
     * @return bool 閺勵垰鎯侀幋鎰�?
     */
    public function convertToWebP(string $source, string $destination, string $mime): bool
    {
        $maxSize = 300 * 1024;
        $checkSize = function($path) use ($maxSize) {
            clearstatcache(true, $path);
            if (!file_exists($path)) {
                return false;
            }
            $size = @filesize($path);
            return ($size !== false && $size <= $maxSize);
        };
        
        // WebP閺傚洣娆㈤惄瀛樺复婢跺秴�?
        if ($mime === 'image/webp') {
            $srcSize = @filesize($source);
            if ($source !== $destination) {
                return LowMemoryImageProcessor::streamCopy($source, $destination);
            }
            return true;
        }
        
        // 濡偓閺屻儲鏋冩禒璺恒亣鐏忓骏绱濇径褎鏋冩禒鏈电喘閸忓牅濞囬悽銊ユ嚒娴犮倛顢戝銉ュ徔閿涘牅绗夐崡鐘垫暏PHP閸愬懎鐡ㄩ敍?
        $fileSize = @filesize($source) ?: 0;
        $useCli = ($fileSize > 2 * 1024 * 1024); // 2MB娴犮儰绗傛导妯哄帥閻⑩€揕I
        
        // 娴兼ê鍘涚亸婵婄槸cwebp閸涙垝鎶ょ悰宀嬬礄娑撳秴宕伴悽鈮扝P閸愬懎鐡ㄩ敍?
        if ($useCli && $this->compressor->isExecAvailable()) {
            if ($this->runCwebpToSize($source, $destination, $maxSize, 35, 82, 3)) {
                Logger::info('cwebp conversion succeeded (target-size search)');
                return true;
            }
            if ($this->runCwebpQualitySteps($source, $destination, [80, 65, 50, 40], 3, $checkSize)) {
                return true;
            }
        }
        
        // 濡偓閺屻儲妲搁崥锕€褰叉禒銉ョ暔閸忋劋濞囬悽鈩匘婢跺嫮�?
        $canUseGd = false;
        if (extension_loaded('gd')) {
            $infoMeta = @getimagesize($source);
            $pixels = $infoMeta ? ($infoMeta[0] * $infoMeta[1]) : 0;
            // 闂勫秳缍嗛崓蹇曠闂勬劕鍩楁禒銉ょ箽閹躲倕鍞寸€?
            $canUseGd = ($pixels > 0 && $pixels <= 8000000 && $fileSize <= 10 * 1024 * 1024);
        }
        
        // 鐏忔繆鐦疓D閿涘牆鐨弬鍥︽閿?
        if ($canUseGd) {
            $image = null;
            try {
                switch ($mime) {
                    case 'image/jpeg':
                        if (function_exists('imagecreatefromjpeg')) $image = @imagecreatefromjpeg($source);
                        break;
                    case 'image/png':
                        if (function_exists('imagecreatefrompng')) {
                            $image = @imagecreatefrompng($source);
                            if ($image) {
                                if (function_exists('imagepalettetotruecolor')) imagepalettetotruecolor($image);
                                if (function_exists('imagealphablending')) imagealphablending($image, true);
                                if (function_exists('imagesavealpha')) imagesavealpha($image, true);
                            }
                        }
                        break;
                    case 'image/gif':
                        if (function_exists('imagecreatefromgif')) $image = @imagecreatefromgif($source);
                        break;
                    case 'image/webp':
                        if (function_exists('imagecreatefromwebp')) $image = @imagecreatefromwebp($source);
                        break;
                }
                
                if ($image && function_exists('imagewebp')) {
                    foreach ([85, 70, 50, 30] as $q) {
                        @imagewebp($image, $destination, $q);
                        if ($checkSize($destination)) {
                            unset($image);
                            gc_collect_cycles(); // 瀵搫鍩楅崹鍐ㄦ簢閸ョ偞�?
                            Logger::info("GD鏉烆剚宕查幋鎰�?(quality=$q)");
                            return true;
                        }
                    }
                    
                    // 鐏忔繆鐦紓鈺佺毈鐏忓搫�?
                    $w = imagesx($image);
                    $h = imagesy($image);
                    foreach ([1920, 1280, 800] as $targetW) {
                        if ($w > $targetW) {
                            $targetH = (int)($h * ($targetW / $w));
                            $scaled = @imagescale($image, $targetW, $targetH);
                            if ($scaled) {
                                @imagewebp($scaled, $destination, 50);
                                unset($scaled);
                                if ($checkSize($destination)) {
                                    unset($image);
                                    gc_collect_cycles();
                                    Logger::info("GD鏉烆剚宕查幋鎰�?(缂傗晜鏂?$targetW)");
                                    return true;
                                }
                            }
                        }
                    }
                    unset($image);
                    gc_collect_cycles();
                }
            } catch (\Throwable $e) {
                if (isset($image)) unset($image);
                gc_collect_cycles();
                Logger::error('GD鏉烆剚宕叉径杈Е: ' . $e->getMessage());
            }
        }
        
        // 鐏忔繆鐦疘magick閿涘牆顩ч弸婊冨讲閻㈩煉绱?
        if (extension_loaded('imagick') && class_exists('\\Imagick')) {
            try {
                $im = new \Imagick($source);
                $im->setImageFormat('webp');
                $im->setImageCompressionQuality(85);
                $ok = $im->writeImage($destination);
                $im->clear();
                $im->destroy();
                gc_collect_cycles();
                if ($ok && file_exists($destination)) {
                    Logger::info('Imagick conversion succeeded');
                    return true;
                }
            } catch (\Throwable $e) {
                gc_collect_cycles();
                Logger::error('Imagick 鏉烆剚宕叉径杈Е: ' . $e->getMessage());
            }
        }
        
        // 閺堚偓閸氬骸鐨剧拠鏄獁ebp閸涙垝鎶ょ悰宀嬬礄婵″倹鐏夋稊瀣濞岋紕鏁ゆ潻鍥风礆
        if (!$useCli && $this->compressor->isExecAvailable()) {
            if ($this->runCwebpToSize($source, $destination, $maxSize, 35, 82, 3)) {
                Logger::info('cwebp conversion succeeded (target-size search)');
                return true;
            }
            if ($this->runCwebpQualitySteps($source, $destination, [80, 65, 50, 40], 3, $checkSize)) {
                return true;
            }
        }
        
        $res = file_exists($destination);
        if (!$res) {
            Logger::error("convertToWebP: 閹碘偓閺堝娴嗛幑銏㈢摜閻ｃ儱娼庢径杈Е $source ($mime)");
        }
        return $res;
    }

    /**
     * 閻㈢喐鍨氱紓鈺冩殣閸?
     * 
     * 閻㈢喐鍨氱粵鏍殣閿涘牊瀵滄导妯哄帥缁狙嶇礆�?
     * 1. 娴ｈ法鏁magick閿涘牐宸濋柌蹇旀付婵傛枻�?
     * 2. 娴ｈ法鏁D�?
     * 3. 娴ｈ法鏁webp閸涙垝鎶ょ悰?
     * 
     * @param string $source 濠ф劖鏋冩禒鎯扮熅�?
     * @param string $destination 閻╊喗鐖ｉ弬鍥︽鐠侯垰�?
     * @param int $maxWidth 閺堚偓婢堆冾啍鎼达讣绱濇妯款�?00px
     * @return bool 閺勵垰鎯侀幋鎰�?
     */
    public function generateThumbnail(string $source, string $destination, int $maxWidth = 300): bool
    {
        $info = @getimagesize($source);
        $wOrig = $info ? $info[0] : 0;
        $hOrig = $info ? $info[1] : 0;
        $srcMime = $info['mime'] ?? '';

        if ($wOrig > 0 && $hOrig > 0 && $this->compressor->isExecAvailable()) {
            $cwebp = $this->getCwebpPath();
            $cmd = $cwebp . ' -quiet -q 58 -m 2 -resize ' . (int)$maxWidth . ' 0 '
                . escapeshellarg($source) . ' -o ' . escapeshellarg($destination) . ' 2>&1';
            $out = [];
            $code = 0;
            @\exec($cmd, $out, $code);
            if ($code === 0 && file_exists($destination)) {
                clearstatcache(true, $destination);
                $thumbSize = @filesize($destination);
                if ($thumbSize !== false && $thumbSize > 0) {
                    return true;
                }
            }
        }
        
        // 鐏忔繆鐦疘magick
        if (class_exists('\\Imagick')) {
            try {
                $im = new \Imagick($source);
                $wI = method_exists($im, 'getImageWidth') ? (int)call_user_func([$im, 'getImageWidth']) : 0;
                $hI = method_exists($im, 'getImageHeight') ? (int)call_user_func([$im, 'getImageHeight']) : 0;
                
                if ($wI > 0 && $hI > 0) {
                    $nw = min($maxWidth, $wI);
                    $nh = (int)round($hI * ($nw / $wI));
                    
                    if (method_exists($im, 'setImageFormat')) {
                        call_user_func([$im, 'setImageFormat'], 'webp');
                    }
                    $resized = false;
                    if (method_exists($im, 'scaleImage')) {
                        call_user_func([$im, 'scaleImage'], $nw, $nh);
                        $resized = true;
                    }
                    if (!$resized && method_exists($im, 'resizeImage')) {
                        $filter = defined('\Imagick::FILTER_LANCZOS') ? constant('\Imagick::FILTER_LANCZOS') : 22;
                        call_user_func([$im, 'resizeImage'], $nw, $nh, $filter, 1);
                        $resized = true;
                    }
                    if (method_exists($im, 'setImageCompressionQuality')) {
                        call_user_func([$im, 'setImageCompressionQuality'], 60);
                    }
                    if (method_exists($im, 'stripImage')) {
                        call_user_func([$im, 'stripImage']);
                    }
                    
                    $ok = method_exists($im, 'writeImage') ? (bool)call_user_func([$im, 'writeImage'], $destination) : false;
                    $im->clear();
                    $im->destroy();
                    
                    if ($ok && file_exists($destination)) return true;
                }
            } catch (\Throwable $e) {
                Logger::error('Imagick缂傗晝鏆愰崶鍓ф晸閹存劕銇戠拹? ' . $e->getMessage());
            }
        }
        
        // 鐏忔繆鐦疓D
        if (extension_loaded('gd')) {
            try {
                $image = null;
                switch ($srcMime) {
                    case 'image/webp':
                        if (function_exists('imagecreatefromwebp')) $image = @imagecreatefromwebp($source);
                        break;
                    case 'image/jpeg':
                        if (function_exists('imagecreatefromjpeg')) $image = @imagecreatefromjpeg($source);
                        break;
                    case 'image/png':
                        if (function_exists('imagecreatefrompng')) $image = @imagecreatefrompng($source);
                        break;
                    case 'image/gif':
                        if (function_exists('imagecreatefromgif')) $image = @imagecreatefromgif($source);
                        break;
                }
                
                if ($image) {
                    $w = imagesx($image);
                    $h = imagesy($image);
                    $nw = min($maxWidth, $w);
                    $nh = (int)round($h * ($nw / $w));
                    
                    $thumb = imagecreatetruecolor($nw, $nh);
                    imagealphablending($thumb, false);
                    imagesavealpha($thumb, true);
                    imagecopyresampled($thumb, $image, 0, 0, 0, 0, $nw, $nh, $w, $h);
                    
                    $ok = @imagewebp($thumb, $destination, 60);
                    unset($image);
                    unset($thumb);
                    
                    if ($ok && file_exists($destination)) return true;
                }
            } catch (\Throwable $e) {
                Logger::error('GD缂傗晝鏆愰崶鍓ф晸閹存劕銇戠拹? ' . $e->getMessage());
            }
        }
        
        // 鐏忔繆鐦痗webp閸涙垝鎶ょ悰?
        return false;
    }
    
    /**
     * 绾喕绻氶惄顔肩秿閸欘垰�?
     * 
     * 濡偓閺屻儱鑻熼崚娑樼紦閻╊喖缍嶉敍宀冾啎缂冾喗顒滅涵顔炬畱閺夊啴�?
     * 
     * @param string $dir 閻╊喖缍嶇捄顖氱�?
     * @return bool 閺勵垰鎯侀幋鎰�?
     */
    public function ensureDirectoryWritable(string $dir): bool
    {
        if (!is_dir($dir)) {
            if (!@mkdir($dir, 0755, true)) {
                Logger::error("閺冪姵纭堕崚娑樼紦閻╊喖�? $dir");
                return false;
            }
        }
        
        if (!is_writable($dir)) {
            @chmod($dir, 0755);
            if (!is_writable($dir)) {
                Logger::error("閻╊喖缍嶆稉宥呭讲閸? $dir");
                return false;
            }
        }
        
        return true;
    }
    
    /**
     * 閼惧嘲褰嘽webp閸涙垝鎶ょ捄顖氱�?
     * 
     * 閺屻儲澹樻い鍝勭碍閿?
     * 1. Windows: bin/cwebp.exe
     * 2. Linux/Mac: bin/cwebp閿涘牓娓剁憰浣稿讲閹笛嗩攽閺夊啴妾洪�?
     * 3. 缁崵绮篜ATH娑擃厾娈慶webp
     * 
     * @return string cwebp閸涙垝鎶ょ捄顖氱�?
     */
    private function getCwebpPath(): string
    {
        if (strtoupper(substr(PHP_OS, 0, 3)) === 'WIN') {
            $local = __DIR__ . '/../../bin/cwebp.exe';
            if (file_exists($local)) return '"' . $local . '"';
        } else {
            $local = __DIR__ . '/../../bin/cwebp';
            if (file_exists($local) && is_executable($local)) {
                return '"' . $local . '"';
            }
        }
        return 'cwebp';
    }

    private function runCwebpToSize(string $source, string $destination, int $targetSize, int $minQuality, int $maxQuality, int $method = 3): bool
    {
        $cwebp = $this->getCwebpPath();
        $cmd = $cwebp
            . ' -quiet -m ' . (int)$method
            . ' -mt -pass 4'
            . ' -size ' . (int)$targetSize
            . ' -qrange ' . (int)$minQuality . ' ' . (int)$maxQuality
            . ' ' . escapeshellarg($source)
            . ' -o ' . escapeshellarg($destination)
            . ' 2>&1';
        $out = [];
        $code = 0;
        @\exec($cmd, $out, $code);

        if ($code !== 0 || !file_exists($destination)) {
            return false;
        }

        clearstatcache(true, $destination);
        $size = @filesize($destination);
        $ok = $size !== false && $size > 0 && $size <= $targetSize;
        if (!$ok) {
            @unlink($destination);
        }
        return $ok;
    }

    private function runCwebpQualitySteps(string $source, string $destination, array $qualities, int $method, callable $checkSize): bool
    {
        $cwebp = $this->getCwebpPath();
        foreach ($qualities as $quality) {
            $cmd = $cwebp
                . ' -quiet -q ' . (int)$quality
                . ' -m ' . (int)$method
                . ' -mt ' . escapeshellarg($source)
                . ' -o ' . escapeshellarg($destination)
                . ' 2>&1';
            $out = [];
            $code = 0;
            @\exec($cmd, $out, $code);
            if ($code === 0 && $checkSize($destination)) {
                Logger::info("cwebp conversion succeeded (quality=" . (int)$quality . ")");
                return true;
            }
            @unlink($destination);
        }

        return false;
    }
    
    /**
     * 閼惧嘲褰囬張宥呭鐠侯垰�?
     * 
     * 閻㈢喐鍨氶崶鍓у閻ㄥ嫯顔栭梻鐢嶳L鐠侯垰绶?
     * 
     * @param string $username 閻劍鍩涢崥?
     * @param string $type 缁鐎烽敍鍧/mobile�?
     * @param string $hash 閺傚洣娆㈤崫鍫濈�?
     * @param string $mime MIME缁鐎烽敍鍫熸弓娴ｈ法鏁ら敍灞肩箽閻ｆ瑧鏁ゆ禍搴㈠⒖鐏炴洩�?
     * @return string URL鐠侯垰绶?
     */
    private function getServedPath(string $username, string $type, string $hash, string $mime): string
    {
        return "/uploads/$username/$type/$hash.webp";
    }
}
