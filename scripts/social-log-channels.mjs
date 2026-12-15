import { readFileSync } from 'node:fs';

const paths = JSON.parse(readFileSync(new URL('../config/social-log-paths.json', import.meta.url), 'utf8'));

export const socialLogChannels = Object.entries(paths).map(([name, directory]) => [
  name, directory + '/error-{date}.log',
]);
