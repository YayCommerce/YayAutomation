import { createTemplateRegistry } from './core/registry';

export { categoryLabels, needsCartTracking, needsProductReviews, rankOf, sendsCustomerEmail } from './core/meta';
export { pluginsOf } from './core/plugins';

/** Every template in the library, from PHP (`automation.templates`): core's, then other plugins'. */
export const { templates, findTemplate, versionsOf } = createTemplateRegistry(window.yayMatikMeta.automation.templates);
