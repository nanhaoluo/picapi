# 代码规范（车规级标准）

## 通用规范

### 车规级要求
- **零容忍错误**：所有代码必须经过严格测试
- **防御性编程**：所有输入必须验证，所有输出必须检查
- **错误处理**：必须处理所有可能的错误情况
- **资源管理**：必须正确释放所有资源（文件句柄、数据库连接等）
- **边界检查**：数组访问、字符串操作必须检查边界
- **空值检查**：所有可能为空的变量必须检查
- **类型安全**：严格类型检查，避免隐式转换

### 代码质量
- 函数单一职责，不超过 50 行
- 圈复杂度不超过 10
- 避免深层嵌套（最多 3 层）
- 避免魔法数字，使用常量
- 必须添加错误日志

## PHP 规范

### 格式化规则
- 使用 Tab 缩进
- 字符串优先使用单引号
- 数组使用短语法 `[]`
- 类名使用 PascalCase
- 函数名使用 snake_case
- 箭头操作符 `->` 前后不要有空格

### 车规级要求
```php
// 必须：参数类型声明
function processImage(string $path, int $quality): bool

// 必须：返回类型声明
function getUser(int $id): ?User

// 必须：空值检查
if ($user === null) {
	Logger::error('User not found');
	return false;
}

// 必须：边界检查
if ($index < 0 || $index >= count($array)) {
	throw new \OutOfBoundsException();
}

// 必须：资源释放
$fp = fopen($file, 'r');
if ($fp === false) {
	Logger::error("Cannot open file: $file");
	return false;
}
try {
	// 处理文件
} finally {
	fclose($fp);
}

// 必须：错误处理
try {
	$result = riskyOperation();
} catch (\Throwable $e) {
	Logger::error('Operation failed: ' . $e->getMessage());
	return false;
}
```

### 禁止行为
```php
// 禁止：未检查的数组访问
$value = $array[$key]; // 错误

// 正确
$value = $array[$key] ?? null;
if ($value === null) {
	Logger::warning("Key not found: $key");
}

// 禁止：未检查的函数返回值
file_put_contents($file, $data); // 错误

// 正确
$result = @file_put_contents($file, $data);
if ($result === false) {
	Logger::error("Write failed: $file");
	return false;
}

// 禁止：魔法数字
if ($size > 204800) { } // 错误

// 正确
const MAX_SIZE = 200 * 1024;
if ($size > self::MAX_SIZE) { }
```

## JavaScript 规范

### 格式化规则
- 使用 Tab 缩进
- 字符串优先使用单引号 `'`
- 比较运算符使用严格相等 `===` 和 `!==`
- 语句末尾必须有分号 `;`
- 函数名与括号之间无空格
- 关键字后有空格（if, for, while, function 等）

### 变量声明
- 优先使用 `const`
- 需要重新赋值时使用 `let`
- 禁止使用 `var`

### 车规级要求
```javascript
// 必须：参数验证
function processImage(file) {
	if (!file) {
		console.error('File is required');
		return { success: false, error: 'File is required' };
	}
	
	if (!file.type.startsWith('image/')) {
		console.error('Invalid file type:', file.type);
		return { success: false, error: 'Invalid file type' };
	}
	
	// 处理逻辑
}

// 必须：边界检查
function getItem(array, index) {
	if (!Array.isArray(array)) {
		console.error('Invalid array');
		return null;
	}
	
	if (index < 0 || index >= array.length) {
		console.error('Index out of bounds:', index);
		return null;
	}
	
	return array[index];
}

// 必须：错误处理
async function uploadFile(file) {
	try {
		const result = await fetch('/api/upload', {
			method: 'POST',
			body: formData
		});
		
		if (!result.ok) {
			throw new Error(`HTTP ${result.status}`);
		}
		
		return await result.json();
		
	} catch (error) {
		console.error('Upload failed:', error);
		return { success: false, error: error.message };
	}
}

// 必须：资源清理
function loadImage(file) {
	const url = URL.createObjectURL(file);
	const img = new Image();
	
	return new Promise((resolve, reject) => {
		img.onload = () => {
			URL.revokeObjectURL(url); // 必须释放
			resolve(img);
		};
		
		img.onerror = () => {
			URL.revokeObjectURL(url); // 必须释放
			reject(new Error('Image load failed'));
		};
		
		img.src = url;
	});
}
```

### 禁止行为
```javascript
// 禁止：未检查的对象访问
const name = user.profile.name; // 错误

// 正确
const name = user?.profile?.name ?? 'Unknown';

// 禁止：未处理的 Promise
fetch('/api/data'); // 错误

// 正确
fetch('/api/data')
	.then(res => res.json())
	.catch(err => console.error('Fetch failed:', err));

// 禁止：魔法数字
if (size > 204800) { } // 错误

// 正确
const MAX_SIZE = 200 * 1024;
if (size > MAX_SIZE) { }
```

## CSS 规范

### 格式化规则
- 使用 Tab 缩进
- 每个属性独占一行
- 属性之间不要有空行
- 规则块之间保留一个空行
- 选择器与 `{` 之间有一个空格

### 示例
```css
/* 正确 */
.selector {
	property: value;
	another-property: value;
}

.another-selector {
	property: value;
}
```

## 代码审查清单

### 必须检查项
- [ ] 所有函数都有类型声明
- [ ] 所有输入都经过验证
- [ ] 所有错误都被捕获和记录
- [ ] 所有资源都被正确释放
- [ ] 没有魔法数字
- [ ] 没有深层嵌套（>3层）
- [ ] 函数长度合理（<50行）
- [ ] 添加了必要的日志
- [ ] 边界条件都被处理
- [ ] 空值情况都被处理
