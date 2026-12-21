import { useEffect, useRef } from 'react';
import { Loader2 } from 'lucide-react';
import { Link, useNavigate, useParams } from 'react-router';
import { __ } from '@wordpress/i18n';

import { errorMessage } from '../../api/workflow.api';
import { useUpgradeMutation } from '../../api/workflow.query';

/** A plugin's "Use a YayMatik workflow" link: copies the plugin's settings into a new draft, then opens it in the editor. */
export default function UpgradePage() {
  const { featureId = '' } = useParams();
  const navigate = useNavigate();
  const upgrade = useUpgradeMutation();
  // StrictMode runs effects twice in development: one click must make one workflow.
  const started = useRef('');

  useEffect(() => {
    if (started.current === featureId) return;
    started.current = featureId;
    upgrade.mutate(
      { feature: featureId },
      { onSuccess: (workflow) => navigate(`/workflows/${workflow.id}/edit`, { replace: true }) },
    );
  }, [featureId, navigate, upgrade]);

  return (
    <div className="flex flex-col items-center gap-3 py-24 text-sm">
      {upgrade.isError ? (
        <>
          <p>{errorMessage(upgrade.error)}</p>
          <Link className="text-primary underline" to="/workflows">
            {__('Go to workflows', 'yaymatik-automation-for-woocommerce')}
          </Link>
        </>
      ) : (
        <p className="text-muted-foreground flex items-center gap-2">
          <Loader2 className="size-4 animate-spin" />
          {__('Copying your settings into a new workflow…', 'yaymatik-automation-for-woocommerce')}
        </p>
      )}
    </div>
  );
}
