import { register } from 'node:module';

// 与 node-alias-hooks.mjs 配套：在 node 单测进程里注册 @/ 与 @turaidc/shared/ 的解析钩子。
// 运行方式：node --experimental-strip-types --import ./tests/register-node-alias.mjs --test tests/*.test.mjs
register('./node-alias-hooks.mjs', import.meta.url);