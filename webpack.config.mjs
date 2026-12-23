import wpConfig from '@wordpress/scripts/config/webpack.config.js';
import { AuditBundlePlugin } from './bin/ci/audit-bundle-plugin.mjs';

// Use WordPress Scripts defaults so it emits index.js and index.asset.php per block.json.
export default (env = {}, argv = {}) => {
  const base = typeof wpConfig === 'function' ? wpConfig(env, argv) : wpConfig;
  const guard = config => ({
    ...config,
    plugins: [...(config.plugins ?? []), new AuditBundlePlugin()],
  });
  return Array.isArray(base) ? base.map(guard) : guard(base);
};
