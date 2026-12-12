import { useEffect, useState } from 'react';
import ApiKeysPanel from '../components/providers/ApiKeysPanel';
import ProviderRegistryCard from '../components/providers/ProviderRegistryCard';
import WorkStepBox from '../components/providers/WorkStepBox';
import AlertMessage from '../components/ui/AlertMessage';
import EmptyState from '../components/ui/EmptyState';
import LoadingSpinner from '../components/ui/LoadingSpinner';
import { ApiError } from '../services/apiClient';
import { listProviders } from '../services/providerService';
import { listWorkSteps } from '../services/workStepService';

export default function ProvidersPage() {
  const [providers, setProviders] = useState([]);
  const [meta, setMeta] = useState(null);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState('');
  const [forbidden, setForbidden] = useState(false);
  const [boxes, setBoxes] = useState([]);

  useEffect(() => {
    let cancelled = false;

    async function load() {
      setLoading(true);
      setError('');
      setForbidden(false);

      try {
        const result = await listProviders({ perPage: 50 });
        const steps = await listWorkSteps();
        if (!cancelled) {
          setProviders(result.data);
          setMeta(result.meta);
          setBoxes(Array.isArray(steps) ? steps : []);
        }
      } catch (err) {
        if (!cancelled) {
          setProviders([]);
          setMeta(null);
          if (err instanceof ApiError && err.status === 403) {
            setForbidden(true);
            setError('');
          } else {
            setError(err instanceof ApiError ? err.message : 'Unable to load providers.');
          }
        }
      } finally {
        if (!cancelled) {
          setLoading(false);
        }
      }
    }

    load();

    return () => {
      cancelled = true;
    };
  }, []);

  function handleUpdated(nextProvider) {
    setProviders((current) => current.map((item) => (item.id === nextProvider.id ? nextProvider : item)));
  }

  return (
    <div className="providers-page">
      <div className="page-toolbar d-flex flex-wrap align-items-start justify-content-between gap-3">
        <div>
          <h1 className="visually-hidden">AI services</h1>
          <p className="page-lede mb-0">
            Pick a platform for each kind of work, paste a key, and save. The app checks the key for free. A key already in .env still wins.
          </p>
        </div>
      </div>

      {error ? (
        <div className="mb-4">
          <AlertMessage>{error}</AlertMessage>
        </div>
      ) : null}

      {loading ? <LoadingSpinner label="Loading providers…" /> : null}

      {!loading && !forbidden ? (
        <div className="d-grid gap-3 mb-4">
          {boxes.map((box) => (
            <WorkStepBox
              key={box.step}
              box={box}
              onChanged={() => {
                listWorkSteps().then((steps) => setBoxes(Array.isArray(steps) ? steps : [])).catch(() => {});
              }}
            />
          ))}
        </div>
      ) : null}

      {!loading && !forbidden ? (
        <details className="mb-4">
          <summary className="h6">Advanced: keys by platform</summary>
          <div className="mt-3">
            <ApiKeysPanel />
          </div>
        </details>
      ) : null}

      {!loading && forbidden ? (
        <EmptyState
          icon="bi-shield-lock"
          title="Administrator access required"
          description="Provider management is limited to administrators. Ask an admin, or run php artisan hn9:user-role <email> admin."
        />
      ) : null}

      {!loading && !forbidden && !error && providers.length === 0 ? (
        <EmptyState
          icon="bi-hdd-network"
          title="No AI services yet"
          description="No AI services have been added yet."
        />
      ) : null}

      {!loading && !forbidden && providers.length > 0 ? (
        <div className="d-flex flex-column gap-4">
          {providers.map((provider) => (
            <ProviderRegistryCard key={provider.id} provider={provider} onUpdated={handleUpdated} />
          ))}
          {meta?.total ? (
            <p className="small text-secondary mb-0">
              Showing {providers.length} of {meta.total} AI service{meta.total === 1 ? '' : 's'}.
            </p>
          ) : null}
        </div>
      ) : null}
    </div>
  );
}
