export interface Field {
  name: string;
  location: 'query' | 'path' | 'body' | 'header';
  type: string;
  required: boolean;
  example: unknown;
  description: string;
  enum?: (number | string)[];
  minimum?: number;
  maximum?: number;
  minLength?: number;
  maxLength?: number;
  minItems?: number;
  maxItems?: number;
  format?: string;
  pattern?: string;
  uniqueItems?: boolean;
  items?: Pick<Field, 'type' | 'enum' | 'minimum' | 'maximum'>;
}

export interface Operation {
  id: string;
  group: string;
  title: string;
  method: 'GET' | 'POST';
  path: string;
  scope: string;
  description: string;
  effect: string;
  errors?: { status: string; code: number; description: string }[];
  parameters: Field[];
  example: unknown;
}

export interface Catalog {
  release: number;
  published: string;
  live: string[];
  catalog: { groups: { id: string; title: string }[]; detail: Operation[] };
}

export interface Sdk {
  release: number;
  name: string;
  sha256: string;
  source: string;
}

export const clients = { python: 'Python', php: 'PHP', node: 'Node.js', go: 'Go', java: 'Java' };
export const languages = { curl: 'cURL', ...clients };
export type Client = keyof typeof clients;
export type Language = keyof typeof languages;
export const fieldKey = (field: Field) => `${field.location}.${field.name}`;

export const isSecret = (name: string) => /^(?:password(?:_confirmation)?|quote_token)$/.test(name);
// 订单列表使用同名查询参数查找已有订单，不应生成新标识。
export const isNonce = (field: Field) =>
  (field.location === 'body' && field.name === 'idempotency_key') ||
  (field.location === 'header' && field.name === 'Idempotency-Key');
export function newNonce() {
  return Array.from(crypto.getRandomValues(new Uint8Array(16)), (byte) => byte.toString(16).padStart(2, '0')).join('');
}

export function examples(op: Operation): Record<string, string> {
  return Object.fromEntries(
    op.parameters.map((f) => [
      fieldKey(f),
      isNonce(f)
        ? newNonce()
        : isSecret(f.name) || f.name === 'confirm' || f.example == null
          ? ''
          : typeof f.example === 'object'
            ? JSON.stringify(f.example)
            : String(f.example),
    ]),
  );
}

function parse(field: Field, value: string): unknown {
  if (field.location === 'header' && isNonce(field) && !/^[\w-]{16,64}$/.test(value)) throw new Error(field.name);
  if (field.pattern && !new RegExp(field.pattern).test(value)) throw new Error(field.name);
  if (field.enum && !field.enum.some((item) => String(item) === value)) throw new Error(field.name);
  if (field.type === 'integer') {
    const n = Number(value);
    if (
      !/^-?\d+$/.test(value) ||
      !Number.isSafeInteger(n) ||
      n < (field.minimum ?? -Infinity) ||
      n > (field.maximum ?? Infinity)
    ) {
      throw new Error(field.name);
    }
    return n;
  }
  if (field.type === 'boolean') {
    if (value !== 'true' && value !== 'false') throw new Error(field.name);
    return value === 'true';
  }
  if (field.type === 'object' || field.type === 'array') {
    const data = JSON.parse(value);
    if (!data || typeof data !== 'object' || Array.isArray(data) !== (field.type === 'array'))
      throw new Error(field.name);
    if (Array.isArray(data) && (data.length < (field.minItems ?? 0) || data.length > (field.maxItems ?? Infinity)))
      throw new Error(field.name);
    if (Array.isArray(data)) {
      if (field.uniqueItems && new Set(data).size !== data.length) throw new Error(field.name);
      const item = field.items;
      if (item) {
        for (const v of data) {
          if (
            item.type === 'integer' &&
            (!Number.isSafeInteger(v) || v < (item.minimum ?? -Infinity) || v > (item.maximum ?? Infinity))
          ) {
            throw new Error(field.name);
          }
          if (item.type === 'string' && typeof v !== 'string') throw new Error(field.name);
          if (item.enum && !item.enum.includes(v)) throw new Error(field.name);
        }
      }
    }
    return data;
  }
  if (field.location === 'path' && !/^[\w-]{1,128}$/.test(value)) throw new Error(field.name);
  if (
    field.format === 'date' &&
    (!/^\d{4}-\d\d-\d\d$/.test(value) || new Date(value).toISOString().slice(0, 10) !== value)
  ) {
    throw new Error(field.name);
  }
  if (field.format === 'uuid' && !/^[a-f0-9]{8}-(?:[a-f0-9]{4}-){3}[a-f0-9]{12}$/i.test(value))
    throw new Error(field.name);
  if ([...value].length < (field.minLength ?? 0) || [...value].length > (field.maxLength ?? Infinity))
    throw new Error(field.name);
  return value;
}

export function requestParts(op: Operation, values: Record<string, string>) {
  let path = op.path;
  const query = new URLSearchParams();
  const body: Record<string, unknown> = Object.create(null);
  let nonce = '';
  const errors: string[] = [];
  function addQuery(name: string, value: unknown) {
    if (value && typeof value === 'object') {
      Object.entries(value).forEach(([key, item]) => addQuery(`${name}[${key}]`, item));
    } else if (value != null) {
      query.append(name, String(value));
    }
  }
  for (const field of op.parameters) {
    const key = fieldKey(field);
    const raw = values[key] ?? '';
    if (!raw.trim()) {
      if (field.required) errors.push(key);
      continue;
    }
    try {
      const value = parse(field, raw);
      if (op.id === 'batch-product-quotes' && field.name === 'config_by_product') {
        const ids = new Set(values['query.product_ids']?.split(','));
        for (const [id, row] of Object.entries(value as Record<string, unknown>)) {
          if (
            !ids.has(id) ||
            !row ||
            typeof row !== 'object' ||
            Array.isArray(row) ||
            Object.keys(row).length > 100 ||
            Object.values(row).some((v) => typeof v !== 'string' || !v.trim() || [...v].length > 100)
          ) {
            throw new Error(key);
          }
        }
      }
      if (field.location === 'path') path = path.replace(`{${field.name}}`, encodeURIComponent(String(value)));
      else if (field.location === 'query') addQuery(field.name, value);
      else if (field.location === 'header' && field.name === 'Idempotency-Key') nonce = String(value);
      else body[field.name] = isSecret(field.name) ? null : value;
    } catch {
      errors.push(key);
    }
  }
  if ('password_confirmation' in body && values['body.password'] !== values['body.password_confirmation'])
    errors.push('body.password_confirmation');
  for (const [name, value] of Object.entries(body)) {
    const target = /^confirm_(\w+)_id$/.exec(name)?.[1];
    if (target && String(value) !== values[`path.${target}`]) errors.push(`body.${name}`);
  }
  if (Array.isArray(body.service_ids) && body.confirm_count !== body.service_ids.length)
    errors.push('body.confirm_count');
  for (const [from, to] of [
    ['created_from', 'created_to'],
    ['expires_from', 'expires_to'],
    ['start_date', 'end_date'],
    ['start', 'end'],
  ]) {
    const a = values[`query.${from}`];
    const b = values[`query.${to}`];
    if (a && b && (from === 'start' ? Number(a) > Number(b) : a > b)) errors.push(`query.${to}`);
  }
  const suffix = query.toString();
  return {
    path: path + (suffix ? `?${suffix}` : ''),
    errors,
    nonce,
    body: Object.keys(body).length ? JSON.stringify(body) : '',
  };
}

const quote = (v: string) => `'${v.replaceAll("'", "'\\''")}'`;
const php = (v: string) => `'${v.replaceAll('\\', '\\\\').replaceAll("'", "\\'")}'`;

// 仅插入转义后的参数，令牌始终由调用者的运行环境提供。
export function snippet(language: Language, method: string, url: string, body: string, nonce = ''): string {
  const endpoint = JSON.stringify(url);
  const data = JSON.stringify(body);
  const headers = nonce && /^[\w-]{16,64}$/.test(nonce) ? nonce : '';
  // 密码和报价令牌从运行环境读取，表单只在本地校验这几个字段。
  const fields = Object.keys(JSON.parse(body || '{}')).filter(isSecret);
  const env = (name: string) => (name === 'quote_token' ? 'OPEN_API_QUOTE_TOKEN' : 'OPEN_API_PASSWORD');
  const pythonBody = fields.length
    ? `dict(json.loads(${data}), ${fields.map((k) => `${k}=os.environ["${env(k)}"]`).join(', ')})`
    : '';
  const goBody = fields.length
    ? `
    var payload map[string]json.RawMessage
    if err := json.Unmarshal([]byte(${data}), &payload); err != nil { panic(err) }
    ${fields.map((k) => `payload["${k}"], _ = json.Marshal(os.Getenv("${env(k)}"))`).join('\n    ')}
    raw, err := json.Marshal(payload)
    if err != nil { panic(err) }`
    : '';
  const javaBody = fields.length
    ? `${Object.entries(JSON.parse(body))
        .map(([k, v], i) => {
          const prefix = JSON.stringify(`${(i ? ',' : '{') + JSON.stringify(k)}:`);
          return `${prefix} + ${isSecret(k) ? `jsonEnv("${env(k)}")` : JSON.stringify(JSON.stringify(v))}`;
        })
        .join(' + ')} + "}"`
    : data;
  switch (language) {
    case 'curl':
      return [
        ...(pythonBody ? [`python3 -c ${quote(`import json, os; print(json.dumps(${pythonBody}))`)} |`] : []),
        `curl --request ${method} ${quote(url)}`,
        '  --header "Authorization: Bearer $OPEN_API_KEY"',
        "  --header 'Accept: application/json'",
        ...(headers ? [`  --header 'Idempotency-Key: ${headers}'`] : []),
        ...(body
          ? [
              "  --header 'Content-Type: application/json'",
              pythonBody ? `  --data-binary @-` : `  --data-raw ${quote(body)}`,
            ]
          : []),
      ].join(' \\\n');
    case 'python':
      return `${pythonBody ? 'import json\n' : ''}import os
import requests

response = requests.request("${method}", ${endpoint},
    headers={"Authorization": "Bearer " + os.environ["OPEN_API_KEY"],
             "Accept": "application/json", "Content-Type": "application/json"${headers ? `, "Idempotency-Key": "${headers}"` : ''}},${pythonBody ? `\n    json=${pythonBody},` : body ? `\n    data=${data}.encode("utf-8"),` : ''}
    timeout=30, allow_redirects=False)
print(response.status_code, response.text)`;
    case 'php':
      return `<?php
${
  fields.length
    ? `$payload = json_decode(${php(body)}, false, 512, JSON_THROW_ON_ERROR);
${fields.map((k) => `$payload->${k} = getenv('${env(k)}');`).join('\n')}
`
    : ''
}$ch = curl_init(${php(url)});
curl_setopt_array($ch, [
    CURLOPT_CUSTOMREQUEST => '${method}',
    CURLOPT_HTTPHEADER => [
        'Authorization: Bearer '.getenv('OPEN_API_KEY'),
        'Accept: application/json',
        'Content-Type: application/json',${headers ? `\n        'Idempotency-Key: ${headers}',` : ''}
    ],${body ? `\n    CURLOPT_POSTFIELDS => ${fields.length ? 'json_encode($payload, JSON_THROW_ON_ERROR)' : php(body)},` : ''}
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_TIMEOUT => 30,
]);
$result = curl_exec($ch);
if ($result === false) throw new RuntimeException(curl_error($ch));
echo curl_getinfo($ch, CURLINFO_RESPONSE_CODE), " ", $result;`;
    case 'node':
      return `// Node.js 18+ · .mjs
const response = await fetch(${endpoint}, {
  method: "${method}",
  headers: {
    Authorization: "Bearer " + process.env.OPEN_API_KEY,
    Accept: "application/json",
    "Content-Type": "application/json",${headers ? `\n    "Idempotency-Key": "${headers}",` : ''}
  },${body ? `\n  body: ${fields.length ? `JSON.stringify({ ...JSON.parse(${data}), ${fields.map((k) => `${k}: process.env.${env(k)}`).join(', ')} })` : data},` : ''}
  redirect: "error",
  signal: AbortSignal.timeout(30000),
});
console.log(response.status, await response.text());`;
    case 'go':
      return `package main

import (
    "fmt"${fields.length ? '\n    "encoding/json"' : ''}
    "io"
    "net/http"
    "os"${body ? '\n    "strings"' : ''}
    "time"
)

func main() {${goBody}
    req, err := http.NewRequest("${method}", ${endpoint}, ${body ? `strings.NewReader(${fields.length ? 'string(raw)' : data})` : 'nil'})
    if err != nil { panic(err) }
    req.Header.Set("Authorization", "Bearer "+os.Getenv("OPEN_API_KEY"))
    req.Header.Set("Accept", "application/json")
    req.Header.Set("Content-Type", "application/json")${headers ? `\n    req.Header.Set("Idempotency-Key", "${headers}")` : ''}
    client := http.Client{Timeout: 30*time.Second, CheckRedirect: func(*http.Request, []*http.Request) error { return http.ErrUseLastResponse }}
    res, err := client.Do(req)
    if err != nil { panic(err) }
    defer res.Body.Close()
    result, err := io.ReadAll(res.Body)
    if err != nil { panic(err) }
    fmt.Println(res.StatusCode, string(result))
}`;
    case 'java':
      return `import java.net.URI;
import java.net.http.*;
import java.time.Duration;

class Main {${
        fields.length
          ? `
    static String jsonEnv(String name) {
        StringBuilder out = new StringBuilder("\\\"");
        System.getenv(name).chars().forEach(c -> out.append(String.format("\\\\u%04x", c)));
        return out.append("\\\"").toString();
    }`
          : ''
      }
    public static void main(String[] args) throws Exception {
        var request = HttpRequest.newBuilder(URI.create(${endpoint}))
            .header("Authorization", "Bearer " + System.getenv("OPEN_API_KEY"))
            .header("Accept", "application/json")
            .header("Content-Type", "application/json")${headers ? `\n            .header("Idempotency-Key", "${headers}")` : ''}
            .timeout(Duration.ofSeconds(30))
            .method("${method}", HttpRequest.BodyPublishers.${body ? `ofString(${javaBody})` : 'noBody()'})
            .build();
        var response = HttpClient.newHttpClient().send(request, HttpResponse.BodyHandlers.ofString());
        System.out.println(response.statusCode() + " " + response.body());
    }
}`;
  }
}
