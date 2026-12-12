import { Fragment, useEffect, useMemo, useState } from 'react';
import { Link } from 'react-router-dom';
import AlertMessage from '../components/ui/AlertMessage';
import EmptyState from '../components/ui/EmptyState';
import LoadingSpinner from '../components/ui/LoadingSpinner';
import { ApiError } from '../services/apiClient';
import { friendlyError } from '../services/studioMessages';
import { formatInr, formatUsd, istDayLabel, notPriced, sourceLabel } from '../services/usageFormat';
import { getUsage, saveUsagePrices } from '../services/usageService';
import { BusyButton } from '../components/studio/StudioUi';

function todayIst() {
  return new Intl.DateTimeFormat('en-CA', { timeZone: 'Asia/Kolkata', year: 'numeric', month: '2-digit', day: '2-digit' }).format(new Date());
}

const EMPTY_FILTERS = { from: todayIst(), to: todayIst(), step: '', provider: '', project: '' };

export default function UsagePage() {
  const [filters, setFilters] = useState(EMPTY_FILTERS);
  const [draft, setDraft] = useState(EMPTY_FILTERS);
  const [page, setPage] = useState(1);
  const [report, setReport] = useState(null);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState('');
  const [forbidden, setForbidden] = useState(false);
  const [prices, setPrices] = useState([]);
  const [rate, setRate] = useState('');
  const [rateLocked, setRateLocked] = useState(false);
  const [barMode, setBarMode] = useState('cost');
  const [openProject, setOpenProject] = useState('');
  const [saving, setSaving] = useState(false);
  const [removed, setRemoved] = useState([]);

  async function load(nextFilters = filters, nextPage = page) {
    setLoading(true);
    setError('');
    setForbidden(false);
    try {
      const data = await getUsage({ ...nextFilters, page: nextPage, per_page: 10 });
      setReport(data);
      setPrices(Array.isArray(data?.prices) ? data.prices.map((row) => ({ ...row })) : []);
      setRate(data?.fx?.usd_inr ?? '');
      setRateLocked(data?.fx?.locked === true);
      setRemoved([]);
    } catch (err) {
      setReport(null);
      if (err instanceof ApiError && err.status === 403) {
        setForbidden(true);
      } else {
        setError(friendlyError(err, 'Usage could not be loaded.'));
      }
    } finally {
      setLoading(false);
    }
  }

  useEffect(() => {
    load(EMPTY_FILTERS, 1);
    // The first load uses today's IST dates.
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, []);

  const maxBar = useMemo(() => {
    const days = report?.days || [];
    const values = days.map((day) => (barMode === 'units' ? Number(day.units) || 0 : Number(day.cost_usd) || 0));
    return Math.max(1, ...values);
  }, [report, barMode]);

  function updatePrice(index, field, value) {
    setPrices((current) => current.map((row, rowIndex) => (rowIndex === index ? { ...row, [field]: value } : row)));
  }

  async function savePrices() {
    setSaving(true);
    setError('');
    try {
      const payload = {
        prices: prices
          .filter((row) => !row.locked)
          .map((row) => ({
            provider_slug: row.provider_slug,
            model: row.model,
            unit_type: row.unit_type,
            input_usd_per_1m: row.input_usd_per_1m === '' ? null : row.input_usd_per_1m,
            output_usd_per_1m: row.output_usd_per_1m === '' ? null : row.output_usd_per_1m,
            usd_per_unit: row.usd_per_unit === '' ? null : row.usd_per_unit,
          })),
        removed,
      };
      if (!rateLocked && rate !== '') payload.usd_inr_rate = rate;
      await saveUsagePrices(payload);
      await load(filters, page);
    } catch (err) {
      setError(friendlyError(err, 'Prices could not be saved.'));
    } finally {
      setSaving(false);
    }
  }

  function addPrice() {
    setPrices((current) => [
      ...current,
      { provider_slug: '', model: '', unit_type: 'request', input_usd_per_1m: '', output_usd_per_1m: '', usd_per_unit: '', source: 'edited', locked: false },
    ]);
  }

  if (forbidden) {
    return (
      <EmptyState
        icon="bi-shield-lock"
        title="Administrator access required"
        description="Usage is limited to administrators."
      />
    );
  }

  const summary = report?.summary || {};
  const empty = !loading && report && summary.calls === 0;

  return (
    <div className="usage-page">
      <div className="page-toolbar">
        <h1 className="h3">Usage</h1>
        <p className="page-lede mb-0">What each kind of work cost. Amounts are estimates. Dates are India time.</p>
      </div>
      {error ? <div className="mb-3"><AlertMessage>{error}</AlertMessage></div> : null}
      {loading ? <LoadingSpinner label="Loading usage…" /> : null}

      {!loading && report ? (
        <>
          <form
            className="row g-2 align-items-end mb-4"
            onSubmit={(event) => {
              event.preventDefault();
              setFilters(draft);
              setPage(1);
              load(draft, 1);
            }}
          >
            <div className="col-6 col-md-2">
              <label className="form-label" htmlFor="usage-from">From</label>
              <input id="usage-from" className="form-control" type="date" value={draft.from} onChange={(event) => setDraft({ ...draft, from: event.target.value })} />
            </div>
            <div className="col-6 col-md-2">
              <label className="form-label" htmlFor="usage-to">To</label>
              <input id="usage-to" className="form-control" type="date" value={draft.to} onChange={(event) => setDraft({ ...draft, to: event.target.value })} />
            </div>
            <div className="col-6 col-md-2">
              <label className="form-label" htmlFor="usage-step">Step</label>
              <input id="usage-step" className="form-control" value={draft.step} onChange={(event) => setDraft({ ...draft, step: event.target.value })} />
            </div>
            <div className="col-6 col-md-2">
              <label className="form-label" htmlFor="usage-platform">Platform</label>
              <input id="usage-platform" className="form-control" value={draft.provider} onChange={(event) => setDraft({ ...draft, provider: event.target.value })} />
            </div>
            <div className="col-12 col-md-2">
              <label className="form-label" htmlFor="usage-project">Project</label>
              <input id="usage-project" className="form-control" value={draft.project} placeholder="Project id" onChange={(event) => setDraft({ ...draft, project: event.target.value })} />
            </div>
            <div className="col-12 col-md-2 d-flex gap-2">
              <button className="btn btn-primary" type="submit">Apply</button>
              <button
                className="btn btn-outline-secondary"
                type="button"
                onClick={() => {
                  setDraft(EMPTY_FILTERS);
                  setFilters(EMPTY_FILTERS);
                  setPage(1);
                  load(EMPTY_FILTERS, 1);
                }}
              >
                Clear
              </button>
            </div>
          </form>

          {empty ? (
            <EmptyState
              icon="bi-bar-chart"
              title="No usage in these dates"
              description="Save a platform on AI services, then generate. Text, image, and voice history starts from this update."
            >
              <Link to="/providers">Open AI services</Link>
            </EmptyState>
          ) : null}

          <div className="row g-3 mb-4">
            {[
              ['Calls', summary.calls ?? 0],
              ['Tokens / units', `${summary.tokens_in ?? 0} in / ${summary.tokens_out ?? 0} out`],
              ['Spent ₹', formatInr(summary.spent_inr)],
              ['Spent $', formatUsd(summary.spent_usd)],
              ['Reserved ₹', formatInr(summary.reserved_inr)],
              ['Not priced', summary.not_priced_calls ?? 0],
            ].map(([label, value]) => (
              <div className="col-6 col-md-4 col-xl-2" key={label}>
                <div className="border rounded p-3 h-100">
                  <div className="small text-secondary">{label}</div>
                  <div className="fw-semibold">{value}</div>
                </div>
              </div>
            ))}
          </div>
          <p className="small text-secondary">Reserved (queued, not sent) is not included in Spent.</p>
          {report.history_note ? <p className="small text-secondary">{report.history_note}</p> : null}

          <h2 className="h5">By step</h2>
          <div className="table-responsive mb-4">
            <table className="table table-sm">
              <thead>
                <tr><th>Step</th><th>Calls</th><th>Spent $</th><th>Reserved $</th></tr>
              </thead>
              <tbody>
                {(report.by_step || []).map((row) => (
                  <tr key={row.step}><td>{row.step}</td><td>{row.calls}</td><td>{formatUsd(row.spent_usd)}</td><td>{formatUsd(row.reserved_usd)}</td></tr>
                ))}
              </tbody>
            </table>
          </div>

          <h2 className="h5">By platform</h2>
          <div className="table-responsive mb-4">
            <table className="table table-sm">
              <thead>
                <tr><th>Platform</th><th>Calls</th><th>Share</th><th>Spent $</th></tr>
              </thead>
              <tbody>
                {(report.by_provider || []).map((row) => (
                  <tr key={row.provider_slug}>
                    <td>{row.provider_slug}</td>
                    <td>{row.calls}</td>
                    <td style={{ minWidth: 140 }}>
                      <div className="progress" role="img" aria-label={`${row.share || 0}%`}>
                        <div className="progress-bar" style={{ width: `${Math.min(100, Number(row.share) || 0)}%` }} />
                      </div>
                      <span className="small">{row.share ?? 0}%</span>
                    </td>
                    <td>{formatUsd(row.spent_usd)}</td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>

          <h2 className="h5">Per project</h2>
          <div className="table-responsive mb-4">
            <table className="table table-sm">
              <thead>
                <tr><th>Project</th><th>Calls</th><th>Spent $</th><th>Reserved $</th></tr>
              </thead>
              <tbody>
                {(report.projects?.items || []).map((item) => {
                  const id = item.project?.id || item.project?.name;
                  const open = openProject === id;
                  return (
                    <Fragment key={id}>
                      <tr>
                        <td>
                          <button type="button" className="btn btn-link btn-sm px-0" onClick={() => setOpenProject(open ? '' : id)}>
                            {item.project?.name || 'No project'}
                          </button>
                        </td>
                        <td>{item.totals?.calls ?? 0}</td>
                        <td>{formatUsd(item.totals?.spent_usd)}</td>
                        <td>{formatUsd(item.totals?.reserved_usd)}</td>
                      </tr>
                      {open ? (
                        <tr key={`${id}-calls`}>
                          <td colSpan={4}>
                            <ul className="small mb-0">
                              {(item.calls || []).map((call) => (
                                <li key={call.id}>{call.day} · {call.step} · {call.provider} · {call.units} {call.unit_type} · {notPriced(call.reported_usd ?? call.estimated_usd)}</li>
                              ))}
                            </ul>
                          </td>
                        </tr>
                      ) : null}
                    </Fragment>
                  );
                })}
              </tbody>
            </table>
          </div>
          <div className="d-flex gap-2 mb-4">
            <button type="button" className="btn btn-outline-secondary btn-sm" disabled={page <= 1} onClick={() => { const next = page - 1; setPage(next); load(filters, next); }}>Previous</button>
            <button type="button" className="btn btn-outline-secondary btn-sm" disabled={page * 10 >= (report.projects?.total || 0)} onClick={() => { const next = page + 1; setPage(next); load(filters, next); }}>Next</button>
          </div>

          <div className="d-flex justify-content-between align-items-center">
            <h2 className="h5 mb-0">By day</h2>
            <div className="btn-group btn-group-sm" role="group" aria-label="Chart values">
              <button type="button" className={`btn ${barMode === 'cost' ? 'btn-primary' : 'btn-outline-primary'}`} onClick={() => setBarMode('cost')}>Cost</button>
              <button type="button" className={`btn ${barMode === 'units' ? 'btn-primary' : 'btn-outline-primary'}`} onClick={() => setBarMode('units')}>Units</button>
            </div>
          </div>
          <div className="d-grid gap-2 my-3">
            {(report.days || []).map((day) => {
              const value = barMode === 'units' ? Number(day.units) || 0 : Number(day.cost_usd) || 0;
              return (
                <div key={day.day}>
                  <div className="d-flex justify-content-between small">
                    <span>{istDayLabel(day.day)}</span>
                    <span>{barMode === 'units' ? value : formatUsd(value)}</span>
                  </div>
                  <div className="progress" style={{ height: 10 }}>
                    <div className="progress-bar" style={{ width: `${(value / maxBar) * 100}%` }} />
                  </div>
                </div>
              );
            })}
          </div>

          <h2 className="h5">Prices <span className="badge text-bg-secondary">Estimated</span></h2>
          <p className="small text-secondary">Correct these from the provider pricing pages. A value set in .env cannot be edited here.</p>
          <div className="mb-3">
            <label className="form-label" htmlFor="usd-inr">USD to INR</label>
            <input id="usd-inr" className="form-control" style={{ maxWidth: 200 }} value={rate} disabled={rateLocked} onChange={(event) => setRate(event.target.value)} />
            {rateLocked ? <div className="form-text">Set in .env</div> : null}
          </div>
          <div className="table-responsive mb-3">
            <table className="table table-sm">
              <thead>
                <tr>
                  <th>Provider</th><th>Model</th><th>Unit</th><th>Input / 1M</th><th>Output / 1M</th><th>Per unit</th><th>Source</th><th />
                </tr>
              </thead>
              <tbody>
                {prices.map((row, index) => (
                  <tr key={`${row.provider_slug}-${row.model}-${row.unit_type}-${index}`}>
                    {['provider_slug', 'model', 'unit_type', 'input_usd_per_1m', 'output_usd_per_1m', 'usd_per_unit'].map((field) => (
                      <td key={field}>
                        <input className="form-control form-control-sm" value={row[field] ?? ''} disabled={row.locked} onChange={(event) => updatePrice(index, field, event.target.value)} />
                      </td>
                    ))}
                    <td>{sourceLabel(row.source)}</td>
                    <td>
                      <button
                        type="button"
                        className="btn btn-outline-danger btn-sm"
                        disabled={row.locked}
                        onClick={() => {
                          if (row.provider_slug && row.model && row.unit_type) {
                            setRemoved((current) => [...current, { provider_slug: row.provider_slug, model: row.model, unit_type: row.unit_type }]);
                          }
                          setPrices((current) => current.filter((_, rowIndex) => rowIndex !== index));
                        }}
                      >
                        Remove
                      </button>
                    </td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
          <div className="d-flex gap-2">
            <button type="button" className="btn btn-outline-primary btn-sm" onClick={addPrice}>Add</button>
            <BusyButton className="btn btn-primary btn-sm" busy={saving} busyLabel="Saving…" onClick={savePrices}>Save</BusyButton>
          </div>
        </>
      ) : null}
    </div>
  );
}
