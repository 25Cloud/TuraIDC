import assert from 'node:assert/strict';

import { authRedirectQuery, resolveRedirectPath } from '../../src/utils/authRedirect.ts';

const FALLBACK = '/client/dashboard';

const accepted = (value: string, expected = value) => {
  assert.equal(resolveRedirectPath(value), expected, `应放行站内路径：${value}`);
};

const rejected = (value: unknown) => {
  assert.equal(resolveRedirectPath(value), FALLBACK, `应回退到控制台首页：${String(value)}`);
  assert.deepEqual(authRedirectQuery(value), {}, `应丢弃不安全的 redirect 查询：${String(value)}`);
};

// 合法站内路径、查询与 hash 原样保留，嵌套查询不能被重复解码拆坏
accepted('/');
accepted('/client/profile');
accepted('/client/payments?order_id=123&from=website');
accepted('/client/payments?order_id=123&next=%2Fclient%2Forders%3Fpage%3D2%26tab%3Dall');
accepted('/client/pay?return_url=https%3A%2F%2Fexample.com%2Fcallback%3Fa%3D1%26b%3D2');
accepted('/client/search?q=%E4%B8%AD%E6%96%87%20%E6%90%9C%E7%B4%A2&tag=a%26b');
accepted('/client/orders/100%25?x=1');
accepted('/client/invoices#/detail');
accepted('/client/pay?order_id=1#pay');

// 退出登录的 Header 会先用 encodeURIComponent 传 redirect，这里只解一层并保留嵌套编码
assert.equal(
  resolveRedirectPath('%2Fclient%2Fpay%3Forder_id%3D1%26next%3D%252Fclient%252Forders%253Fpage%253D2%2526tab%253Dall'),
  '/client/pay?order_id=1&next=%2Fclient%2Forders%3Fpage%3D2%26tab%3Dall',
);
assert.equal(
  resolveRedirectPath(encodeURIComponent('/client/pay?order=1&next=%2Fclient%2Forders%3Fpage%3D2%26tab%3Dall')),
  '/client/pay?order=1&next=%2Fclient%2Forders%3Fpage%3D2%26tab%3Dall',
);
assert.deepEqual(authRedirectQuery('/client/pay?order=1&next=%2Ffoo%3Fa%3D1%26b%3D2'), {
  redirect: '/client/pay?order=1&next=%2Ffoo%3Fa%3D1%26b%3D2',
});
assert.deepEqual(authRedirectQuery('%2Fclient%2Fpay%3Forder%3D1'), { redirect: '/client/pay?order=1' });
assert.deepEqual(authRedirectQuery(undefined), {});
assert.deepEqual(authRedirectQuery(null), {});
assert.deepEqual(authRedirectQuery(''), {});
assert.deepEqual(authRedirectQuery(['/client/orders']), {});

// 非站内绝对路径：外链、协议相对、前端相对路径与各种反斜杠变体
rejected(undefined);
rejected(null);
rejected(123);
rejected(['/client/orders']);
rejected('');
rejected('relative/path');
rejected(' /client/profile');
rejected('https://evil.com');
rejected('http://evil.com/client');
rejected('javascript:alert(1)');
rejected('//evil.com');
rejected('///evil.com');
rejected('//evil.com/client');
rejected('/\\evil.com');
rejected('/\\evil.com/path');
rejected('\\/evil.com');
rejected('\\\\evil.com');
rejected('/client/\\evil.com');
rejected('/client/path\\..\\..\\evil.com');
rejected('/client//evil.com');

// 控制字符、换行、tab 及其它不可见控制符
rejected('/client/profile\n');
rejected('/client/profile\r\nLocation: https://evil.com');
rejected('/client/profile\t');
rejected('/client/pro\u0000file');
rejected('/client/pro\u001Ffile');
rejected('/client/pro\u007Ffile');
rejected('/client/pro\u0085file');
rejected('/client/pro\u2028file');
rejected('\t/client/profile');
rejected('/client/pay?x=1\n');
rejected('/client/pay?x=%0A');
rejected('/client/pay?x=%250D%250A');
rejected('/client/pay?x=%00');
rejected('/client/pay#%09tab');

// 编码绕过：%2F、%5C、控制字符编码、多重编码与畸形编码
rejected('%2F%2Fevil.com');
rejected('%2f%2fevil.com');
rejected('%2F%2Fevil.com%2Fpath');
rejected('%2F%5Cevil.com');
rejected('%2F%252Fevil.com');
rejected('%252F%252Fevil.com');
rejected('/%2F%2Fevil.com');
rejected('/%2f%2fevil.com');
rejected('/%5Cevil.com');
rejected('/%5cevil.com');
rejected('/%5c%5cevil.com');
rejected('/%2F%5Cevil.com');
rejected('/%252F%252Fevil.com');
rejected('/%25252F%25252Fevil.com');
rejected('/%255Cevil.com');
rejected('/%09/client');
rejected('/%0A/client');
rejected('/%0D%0A/client');
rejected('/client/%00evil.com');
rejected('/client/%2e%2e//evil.com');
rejected('/client/%ZZ');
rejected('/client/100%');

// 自定义 fallback 只在拒绝时生效
assert.equal(resolveRedirectPath('//evil.com', '/client/login'), '/client/login');
assert.equal(resolveRedirectPath('/client/profile', '/client/login'), '/client/profile');

console.log('authRedirect tests passed');
