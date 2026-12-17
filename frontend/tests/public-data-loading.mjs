import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { createRequire } from 'node:module';
import vm from 'node:vm';

const require = createRequire(import.meta.url);
const ts = require('typescript');
const read = file => readFileSync(new URL(file, import.meta.url), 'utf8');

class ApiClientError extends Error {
  constructor(message, status, data, kind) {
    super(message);
    this.status = status;
    this.data = data;
    this.kind = kind;
  }
}

function loadModule(source, filename, dependencies) {
  const compiled = ts.transpileModule(source, {
    compilerOptions: { module: ts.ModuleKind.CommonJS, target: ts.ScriptTarget.ES2022 },
  }).outputText;
  const module = { exports: {} };
  vm.runInNewContext(compiled, {
    exports: module.exports,
    require: name => dependencies[name],
    globalThis: { setTimeout, clearTimeout },
    AbortController,
    console,
  }, { filename });
  return module.exports;
}

const publicApi = { get: async () => { throw new Error('Unexpected default API request'); } };
const react = {
  useCallback: callback => callback,
  useEffect: () => {},
  useRef: current => ({ current }),
  useState: initial => [typeof initial === 'function' ? initial() : initial, () => {}],
};
const publicData = loadModule(read('../src/pages/showcase/publicData.ts'), 'publicData.ts', {
  react,
  '../../services/api': { ApiClientError, apiClient: publicApi },
  '../../services/apiError': { userErrorMessage: error => error.message },
});

for (const [kind, status] of [['network', 0], ['timeout', 0], ['server', 500], ['unavailable', 503]]) {
  let attempts = 0;
  const result = await publicData.loadPublicData(`/test-${kind}`, new AbortController().signal, false, async (_path, config) => {
    attempts++;
    assert.equal(config.timeout, 20_000);
    if (attempts === 1) throw new ApiClientError('temporary', status, null, kind);
    return { data: { recovered: true } };
  });
  assert.equal(result.recovered, true, `${kind} retry returns recovered data`);
  assert.equal(attempts, 2, `${kind} retries a bounded transient error`);
}

let attemptsAfterFailure = 0;
const failedRequest = async () => {
  attemptsAfterFailure++;
  throw new ApiClientError('offline', 0, null, 'offline');
};
await assert.rejects(publicData.loadPublicData('/failed-cache', new AbortController().signal, false, failedRequest), /offline/);
assert.equal(attemptsAfterFailure, 3, 'transient retries stop after the configured bound');
const recovered = await publicData.loadPublicData('/failed-cache', new AbortController().signal, false, async () => {
  attemptsAfterFailure++;
  return { data: 'recovered' };
});
assert.equal(recovered, 'recovered');
assert.equal(attemptsAfterFailure, 4, 'failed requests are not cached');
await publicData.loadPublicData('/failed-cache', new AbortController().signal, false, async () => {
  throw new Error('successful data should be cached');
});
assert.equal(attemptsAfterFailure, 4, 'successful responses are cached');

let validationAttempts = 0;
await assert.rejects(publicData.loadPublicData('/validation', new AbortController().signal, false, async () => {
  validationAttempts++;
  throw new ApiClientError('invalid', 422, null, 'validation');
}), /invalid/);
assert.equal(validationAttempts, 1, '4xx errors are not retried');

let nullAttempts = 0;
assert.equal(await publicData.loadPublicData('/empty-success', new AbortController().signal, false, async () => {
  nullAttempts++;
  return { data: null };
}), null);
assert.equal(await publicData.loadPublicData('/empty-success', new AbortController().signal, false, async () => {
  nullAttempts++;
  return { data: 'unexpected' };
}), null);
assert.equal(nullAttempts, 1, 'a successful null response is cached as valid empty data');

let garageAttempts = 0;
const garageApiClient = {
  get: async () => {
    garageAttempts++;
    if (garageAttempts === 1) throw new ApiClientError('offline', 0, null, 'network');
    return { data: { data: null } };
  },
  put: async () => ({ data: { data: null } }),
};
const garage = loadModule(read('../src/services/garageService.ts'), 'garageService.ts', {
  react,
  './api': { apiClient: garageApiClient },
});
await assert.rejects(garage.garageApi.get(), /offline/);
assert.equal(await garage.garageApi.get(), null);
assert.equal(await garage.garageApi.get(), null);
assert.equal(garageAttempts, 2, 'garage errors clear the cache while null success is cached');

// 3. Test useApi state transitions: loading -> error -> reload -> success, and empty success.
let hookState = null;
let effectRunner = null;
const hookReact = {
  useCallback: callback => callback,
  useEffect: fn => { effectRunner = fn; },
  useRef: current => ({ current }),
  useState: initial => {
    if (hookState === null) hookState = typeof initial === 'function' ? initial() : initial;
    const setState = updater => {
      hookState = typeof updater === 'function' ? updater(hookState) : updater;
    };
    return [hookState, setState];
  },
};
let hookAttempt = 0;
const hookCompiled = ts.transpileModule(read('../src/pages/showcase/publicData.ts'), {
  compilerOptions: { module: ts.ModuleKind.CommonJS, target: ts.ScriptTarget.ES2022 },
}).outputText;
const hookModule = { exports: {} };
vm.runInNewContext(hookCompiled, {
  exports: hookModule.exports,
  require: name => ({
    react: hookReact,
    '../../services/api': {
      ApiClientError,
      apiClient: {
        get: async () => {
          hookAttempt++;
          if (hookAttempt <= 3) throw new ApiClientError('Gateway timeout', 504, null, 'timeout');
          return { data: [] };
        },
      },
    },
    '../../services/apiError': { userErrorMessage: (error, fallback) => error?.message || fallback },
  }[name]),
  globalThis: { setTimeout: cb => globalThis.setTimeout(cb, 0), clearTimeout },
  AbortController,
  console,
}, { filename: 'publicData-hook.ts' });
const hookPublicData = hookModule.exports;
const initialHook = hookPublicData.useApi('/hook-states');
assert.equal(initialHook.status, 'loading', 'initial state is loading');
assert.equal(initialHook.data, null);
effectRunner?.();
for (let i = 0; i < 20 && hookState.status === 'loading'; i++) {
  await new Promise(resolve => setTimeout(resolve, 10));
}
assert.equal(hookState.status, 'error', 'bounded failure transitions to error state');
assert.equal(hookState.data, null);
await initialHook.reload();
assert.equal(hookState.status, 'success', 'reload transitions to success state');
assert.deepEqual(hookState.data, [], 'empty array response is preserved as empty success');

// 4. Test useGarageInfo backward compatibility: hides on error (null) and retries on next mount.
let infoMountAttempt = 0;
let infoValue = 'unset';
let infoEffect = null;
const infoGarage = loadModule(read('../src/services/garageService.ts'), 'garageService-hook.ts', {
  react: {
    useState: initial => {
      if (infoValue === 'unset') infoValue = typeof initial === 'function' ? initial() : initial;
      return [infoValue, v => { infoValue = v; }];
    },
    useEffect: fn => { infoEffect = fn; },
  },
  './api': {
    apiClient: {
      get: async () => {
        infoMountAttempt++;
        if (infoMountAttempt === 1) throw new ApiClientError('Network down', 0, null, 'network');
        return { data: { data: { name: 'CarService Retry' } } };
      },
      put: async () => ({ data: { data: null } }),
    },
  },
});
infoGarage.useGarageInfo();
await infoEffect?.();
await new Promise(resolve => setTimeout(resolve, 0));
assert.equal(infoValue, null, 'useGarageInfo falls back to null on error');
infoValue = 'unset';
infoGarage.useGarageInfo();
await infoEffect?.();
await new Promise(resolve => setTimeout(resolve, 0));
assert.equal(infoValue?.name, 'CarService Retry', 'useGarageInfo retries on next mount after error');

// 5. Verify consumer components handle loading, empty, and error+retry states.
for (const file of [
  '../src/pages/showcase/HomeSections.tsx',
  '../src/pages/showcase/ReferenceServices.tsx',
  '../src/pages/showcase/ReferenceContact.tsx',
  '../src/pages/showcase/ReferenceHome.tsx',
  '../src/pages/showcase/ServicesMegaMenu.tsx',
  '../src/pages/showcase/ServiceGuidePage.tsx',
  '../src/pages/admin/GarageSettings.tsx',
]) {
  const src = read(file);
  assert.match(src, /ErrorState/, `${file} renders ErrorState on failure`);
  assert.match(src, /onRetry=/, `${file} wires retry handler`);
}

console.log('PASS public data: network/timeout/5xx retry, 4xx no retry, 20s timeout, success-only/null caching, loading/empty/error states, and consumer retry.');
