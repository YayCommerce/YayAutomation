import { segmentRoutes } from '@edition/segments';
import { createHashRouter, redirect } from 'react-router';

import AppDetailPage from '@/routes/integrations/AppDetailPage';
import IntegrationsPage from '@/routes/integrations/IntegrationsPage';
import Layout from '@/routes/layout/Layout';
import SettingsPage from '@/routes/settings/SettingsPage';
import TagsPage from '@/routes/tags/TagsPage';
import WorkflowEditorPage from '@/routes/workflows/pages/editor/WorkflowEditorPage';
import WorkflowListPage from '@/routes/workflows/pages/list/WorkflowListPage';
import WorkflowOverviewPage from '@/routes/workflows/pages/overview/WorkflowOverviewPage';
import TemplatePreviewPage from '@/routes/workflows/pages/template-preview/TemplatePreviewPage';
import UpgradePage from '@/routes/workflows/pages/upgrade/UpgradePage';

export const router = createHashRouter([
  {
    path: '/',
    element: <Layout />,
    children: [
      {
        index: true,
        loader: () => redirect('/workflows'),
      },
      {
        path: 'workflows',
        children: [
          {
            index: true,
            element: <WorkflowListPage />,
          },
          {
            // Otherwise `templates` would match `:workflowId` and show "Workflow not found".
            path: 'templates',
            loader: () => redirect('/workflows?templates=list'),
          },
          {
            path: 'templates/:templateId',
            element: <TemplatePreviewPage />,
          },
          {
            path: 'upgrade/:featureId',
            element: <UpgradePage />,
          },
          {
            path: ':workflowId',
            element: <WorkflowOverviewPage />,
          },
          {
            path: ':workflowId/edit',
            element: <WorkflowEditorPage />,
          },
        ],
      },
      ...segmentRoutes,
      {
        path: 'integrations',
        children: [
          {
            index: true,
            element: <IntegrationsPage tab="apps" />,
          },
          {
            path: 'incoming',
            element: <IntegrationsPage tab="incoming" />,
          },
          {
            path: 'apps/:appId',
            element: <AppDetailPage />,
          },
        ],
      },
      {
        path: 'tags',
        element: <TagsPage />,
      },
      {
        path: 'settings',
        element: <SettingsPage />,
      },
    ],
  },
]);
