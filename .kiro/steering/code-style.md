# 代码规范

## PHP 规范

### 格式化规则
- 使用 Tab 缩进
- 字符串优先使用单引号
- 数组使用短语法 `[]`
- 类名使用 PascalCase
- 函数名使用 snake_case
- 箭头操作符 `->` 前后不要有空格

### 示例
```php
// 正确
$user->username
$this->imageModel->create()

// 错误
$user -> username
$this -> imageModel -> create()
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
- 优先使用 `let` 和 `const`
- 避免使用 `var`（除非需要函数作用域或全局变量）

### 示例
```javascript
// 正确
const user = { name: 'test' };
let count = 0;

if (count === 0) {
	console.log('zero');
}

// 错误
var user = { name: 'test' };
if(count==0){
	console.log('zero')
}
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

/* 错误 - 属性之间有空行 */
.selector {

	property: value;

	another-property: value;

}
```
