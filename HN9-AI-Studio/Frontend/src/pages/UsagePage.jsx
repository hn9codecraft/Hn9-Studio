import { Fragment, useEffect, useState } from 'react';
import { Link, useSearchParams } from 'react-router-dom';
import PageShell from '../components/ui/PageShell';
import SectionCard from '../components/ui/SectionCard';
import SegmentedControl from '../components/ui/SegmentedControl';
import EmptyState from '../components/ui/EmptyState';
import LoadingSpinner from '../components/ui/LoadingSpinner';
import AlertMessage from '../components/ui/AlertMessage';
import { ApiError } from '../services/apiClient';
import { friendlyError } from '../services/studioMessages';
import {
  chipText,
  defaultRange,
  formatCompact,
  formatCount,
  formatDuration,
  formatInr,
  formatTokens,
  formatUpdated,
  formatUsd,
  sourceLabel,
} from '../services/usageFormat';
import { getUsage, saveUsagePrices } from '../services/usageService';

const STEPS = [
  { value: '', label: 'All Steps' },
  { value: 'text', label: 'Text / Plan' },
  { value: 'character_image', label: 'Character images' },
  { value: 'style_image', label: 'Style images' },
  { value: 'video', label: 'Video' },
  { value: 'voice', label: 'Voice' },
];

const STEP_CHIPS = [
  ['text', 'Text / Plan', ''],
  ['character_image', 'Character images', 'usage-chip--teal'],
  ['style_image', 'Style images', 'usage-chip--violet'],
  ['video', 'Video', 'usage-chip--amber'],
  ['voice', 'Voice', 'usage-chip--sky'],
];

const PROVIDER_CHOICES = ['xai', 'openai', 'gemini', 'claude', 'openrouter', 'elevenlabs', 'runway', 'luma', 'seedance'];

function Chips({ items, tone }) {
  if (!items?.length) return '—';

  return (
    <span className="usage-chips">
      {items.map((item) => (
        <span className={`usage-chip ${tone}`} key={`${item.provider}-${item.model || 'model'}`}>
          {item.unit_type === 'tokens'
            ? chipText(item.label, item.tokens, item.amount_inr)
            : chipText(item.label, null, item.amount_inr ?? null) }
        </span>
      ))}
    </span>
  );
}

function money(value) {
  return value == null ? '—' : formatInr(value);
}

function statusBadge(status) {
  if (status === 'error') return { className: 'status-badge status-badge--error', label: 'Error' };
  if (status === 'queued') return { className: 'status-badge status-badge--queued', label: 'Queued' };

  return { className: 'status-badge status-badge--ok', label: 'OK' };
}

function unitLine(call, side) {
  if (call.unit_type === 'tokens') {
    return side === 'in' ? formatTokens(call.input_tokens) : formatTokens(call.output_tokens);
  }
  if (side === 'out') return 'n/a';
  const noun = call.unit_type === 'images' ? 'images' : call.unit_type === 'seconds' ? 's' : call.unit_type === 'characters' ? 'chars' : call.unit_type;

  return `${formatCompact(call.units)} ${noun}`;
}

function DailyChart({ days, mode, rate }) {
  if (!days?.length) return <p className="text-muted mb-0">No usage matches these filters.</p>
  const measure = (row) => (mode === 'tokens' ? Number(row.tokens) || 0 : Number(row.cost_usd) * Number(rate || 0));
  const max = Math.max(...days.map(measure), 0);
  const summary = days.map((row) => `${row.day} ${mode === 'tokens' ? formatTokens(row.tokens) : formatInr(measure(row))}`).join(', ');

  return (
    <div className="usage-bars" role="img" aria-label={`${mode === 'tokens' ? 'Tokens' : 'Cost'} by day: ${summary}`}>
      {days.map((row) => {
        const value = measure(row);
        const height = max <= 0 ? '4%' : `${Math.max(4, Math.round((value / max) * 100))}%`;

        return (
          <div className="usage-bars__col" key={row.day}>
            <div
              className={`usage-bars__bar${mode === 'tokens' ? ' usage-bars__bar--teal' : ''}${value <= 0 ? ' is-unknown' : ''}`}
              style={{ height }}
              title={mode === 'tokens' ? formatTokens(row.tokens) : formatInr(value)}
            />
            <span className="usage-bars__label">{String(row.day).slice(8)}</span>
          </div>
        );
      })}
    </div>
  );
}

export default function UsagePage() {
  const [params] = useSearchParams();
  const defaults = defaultRange();
  const [from, setFrom] = useState(params.get('from') || defaults.from);
  const [to, setTo] = useState(params.get('to') || defaults.to);
  const [step, setStep] = useState(params.get('step') || '');
  const [provider, setProvider] = useState(params.get('provider') || '');
  const [query, setQuery] = useState(params.get('q') || '');
  const [project, setProject] = useState(params.get('project') || '');
  const [page, setPage] = useState(1);
  const [report, setReport] = useState(null);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState('');
  const [forbidden, setForbidden] = useState(false);
  const [chart, setChart] = useState('cost');
  const [open, setOpen] = useState(() => new Set());
  const [prices, setPrices] = useState([]);
  const [removed, setRemoved] = useState([]);
  const [rate, setRate] = useState('');
  const [rateLocked, setRateLocked] = useState(false);
  const [saving, setSaving] = useState(false);
  const [showAllPrices, setShowAllPrices] = useState(false);
  const [updatedAt, setUpdatedAt] = useState('');

  async function load(next = {}) {
    const filters = { from, to, step, provider, q: query, project, page, per_page: 10, ...next };
    setLoading(true);
    setError('');
    setForbidden(false);
    try {
      const data = await getUsage(filters);
      setReport(data);
      setPrices((data?.prices || []).map((row) => ({ ...row, key: `${row.provider_slug}\0${row.model}\0${row.unit_type}` })));
      setRemoved([]);
      setRate(data?.fx?.usd_inr ?? '');
      setRateLocked(data?.fx?.locked === true);
      setUpdatedAt(new Date().toISOString());
    } catch (err) {
      setReport(null);
      if (err instanceof ApiError && err.status === 403) setForbidden(true);
      else setError(friendlyError(err, 'Usage could not be loaded.'));
    } finally {
      setLoading(false);
    }
  }

  useEffect(() => {
    load({ page: 1 });
    // Initial load uses the default 30-day IST range.
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, []);

  function toggle(id) {
    setOpen((current) => {
      const next = new Set(current);
      if (next.has(id)) next.delete(id);
      else next.add(id);
      return next;
    });
  }

  async function savePrices(event) {
    event.preventDefault();
    setSaving(true);
    setError('');
    try {
      await saveUsagePrices({
        usd_inr_rate: rateLocked ? undefined : rate,
        prices: prices.filter((row) => !row.locked).map((row) => ({
          provider_slug: row.provider_slug,
          model: row.model,
          unit_type: row.unit_type,
          input_usd_per_1m: row.input_usd_per_1m === '' ? null : row.input_usd_per_1m,
          output_usd_per_1m: row.output_usd_per_1m === '' ? null : row.output_usd_per_1m,
          usd_per_unit: row.usd_per_unit === '' ? null : row.usd_per_unit,
        })),
        removed,
      });
      await load({ page });
    } catch (err) {
      setError(friendlyError(err, 'Prices could not be saved.'));
    } finally {
      setSaving(false);
    }
  }

  if (forbidden) {
    return (
      <EmptyState icon="bi-shield-lock" title="Administrator access required" description="Usage is limited to administrators." />
    );
  }

  const summary = report?.summary || {};
  const projects = report?.projects;
  const pageCount = Math.max(1, Math.ceil((projects?.total || 0) / (projects?.per_page || 10)));
  const shownPrices = showAllPrices ? prices : prices.filter((row) => row.source === 'edited' || row.source === 'default' || row.isNew);
  const providerOptions = Array.from(new Set([...(report?.providers || []), ...PROVIDER_CHOICES]));

  return (
    <PageShell
      title="Usage"
      description="Tokens and time come from provider responses. Cost is estimated from the prices below."
      meta={updatedAt ? formatUpdated(updatedAt) : ''}
      actions={(
        <button type="button" className="btn btn-outline-secondary" onClick={() => load({ page })}>
          <i className="bi bi-arrow-clockwise" aria-hidden="true" /> Refresh
        </button>
      )}
    >
      {error ? <AlertMessage>{error}</AlertMessage> : null}
      {loading && !report ? <LoadingSpinner label="Loading usage…" /> : null}

      {report && report.has_any === false ? (
        <SectionCard>
          <EmptyState icon="bi-bar-chart" title="No AI Usage Yet" description="No AI usage yet. Add a key in AI services and generate a story.">
            <Link className="btn btn-primary" to="/providers">AI services</Link>
          </EmptyState>
        </SectionCard>
      ) : null}

      {report && report.has_any !== false ? (
        <>
          <SectionCard
            as="form"
            title="Filters"
            onSubmit={(event) => {
              event.preventDefault();
              setPage(1);
              setOpen(new Set());
              load({ page: 1 });
            }}
          >
            <div className="filter-bar--usage">
              <div className="filter-bar__row">
                <label className="filter-bar__field">From
                  <input className="form-control" type="date" value={from} onChange={(event) => setFrom(event.target.value)} />
                </label>
                <label className="filter-bar__field">To
                  <input className="form-control" type="date" value={to} onChange={(event) => setTo(event.target.value)} />
                </label>
                <label className="filter-bar__field">Step
                  <select className="form-select" value={step} onChange={(event) => setStep(event.target.value)}>
                    {STEPS.map((item) => <option key={item.value || 'all'} value={item.value}>{item.label}</option>)}
                  </select>
                </label>
                <label className="filter-bar__field">Platform
                  <select className="form-select" value={provider} onChange={(event) => setProvider(event.target.value)}>
                    <option value="">All AI</option>
                    {providerOptions.map((slug) => <option key={slug} value={slug}>{slug}</option>)}
                  </select>
                </label>
                <label className="filter-bar__field">Project name
                  <input className="form-control" value={query} placeholder="Project name" onChange={(event) => setQuery(event.target.value)} />
                </label>
                <div className="filter-bar__actions">
                  <button className="btn btn-primary" type="submit">Apply</button>
                  <button
                    className="btn btn-outline-secondary"
                    type="button"
                    onClick={() => {
                      const range = defaultRange();
                      setFrom(range.from);
                      setTo(range.to);
                      setStep('');
                      setProvider('');
                      setQuery('');
                      setProject('');
                      setPage(1);
                      setOpen(new Set());
                      load({ from: range.from, to: range.to, step: '', provider: '', q: '', project: '', page: 1 });
                    }}
                  >
                    Clear
                  </button>
                </div>
              </div>
            </div>
          </SectionCard>

          <SectionCard title="Summary" description="Counts use provider responses. Cost is estimated. Reserved is queued and not sent.">
            <div className="stat-grid stat-grid--6">
              {[
                ['Projects', formatCount(summary.projects), 'indigo'],
                ['AI Calls', formatCount(summary.calls), 'teal'],
                ['Input Tokens', formatTokens(summary.tokens_in), 'amber'],
                ['Output Tokens', formatTokens(summary.tokens_out), 'violet'],
                ['Est. Cost ₹', formatInr(summary.spent_inr), 'sky'],
                ['Reserved ₹', formatInr(summary.reserved_inr), 'rose'],
              ].map(([label, value, tint]) => (
                <div className={`stat-card stat-card--${tint}`} key={label}>
                  <div className="stat-card__label">{label}</div>
                  <div className="stat-card__value">{value}</div>
                </div>
              ))}
            </div>
            {summary.not_priced_calls > 0 ? (
              <p className="usage-note">{formatCount(summary.not_priced_calls)} calls are not priced. Add a price below. Also shown in dollars: {formatUsd(summary.spent_usd)} spent, {formatUsd(summary.reserved_usd)} reserved.</p>
            ) : (
              <p className="usage-note">Reserved (queued, not sent) is not included in Est. Cost. Dollars: {formatUsd(summary.spent_usd)} spent.</p>
            )}
          </SectionCard>

          <div className="section-grid section-grid--2">
            <SectionCard title="By Step">
              <div className="table-responsive">
                <table className="table table-sm align-middle mb-0">
                  <thead><tr><th>Step</th><th>AI · Model</th><th>Calls</th><th>Tokens</th><th>Cost ₹</th></tr></thead>
                  <tbody>
                    {(report.by_step_detail || []).length === 0 ? <tr><td colSpan={5} className="text-muted">No usage matches these filters.</td></tr> : null}
                    {(report.by_step_detail || []).map((row) => (
                      <tr key={`${row.step}-${row.provider}-${row.model}`}>
                        <td>{row.step_label}</td>
                        <td>{row.provider_label}{row.model ? ` ${row.model}` : ''}</td>
                        <td>{formatCount(row.calls)}</td>
                        <td>{formatTokens(row.tokens)}</td>
                        <td>{money(row.cost_inr)}</td>
                      </tr>
                    ))}
                  </tbody>
                </table>
              </div>
            </SectionCard>
            <SectionCard title="By Platform">
              <div className="table-responsive">
                <table className="table table-sm align-middle mb-0">
                  <thead><tr><th>AI</th><th>Calls</th><th>Tokens</th><th>Cost ₹</th><th>Share</th></tr></thead>
                  <tbody>
                    {(report.by_provider || []).length === 0 ? <tr><td colSpan={5} className="text-muted">No usage matches these filters.</td></tr> : null}
                    {(report.by_provider || []).map((row) => (
                      <tr key={row.provider_slug}>
                        <td>{row.provider_slug}</td>
                        <td>{formatCount(row.calls)}</td>
                        <td>{formatTokens(row.units)}</td>
                        <td>{formatInr((row.spent_usd || 0) * (report.fx?.usd_inr || 0))}</td>
                        <td>
                          <span className="share-bar">
                            <span className="share-bar__track"><span className="share-bar__fill" style={{ width: `${Math.min(100, Number(row.share) || 0)}%` }} /></span>
                            <span>{Number(row.share || 0).toFixed(1)}%</span>
                          </span>
                        </td>
                      </tr>
                    ))}
                  </tbody>
                </table>
              </div>
            </SectionCard>
          </div>

          <SectionCard
            title="Per Project"
            flush
            footer={projects && projects.total > projects.per_page ? (
              <>
                <span>Page {projects.page} of {pageCount}</span>
                <span className="usage-pager d-flex gap-2">
                  <button type="button" className="btn btn-outline-secondary btn-sm" disabled={projects.page <= 1} onClick={() => { const next = projects.page - 1; setPage(next); load({ page: next }); }}>Previous</button>
                  <button type="button" className="btn btn-outline-secondary btn-sm" disabled={projects.page >= pageCount} onClick={() => { const next = projects.page + 1; setPage(next); load({ page: next }); }}>Next</button>
                </span>
              </>
            ) : null}
          >
            <div className="table-responsive">
              <table className="table table-sm align-middle mb-0">
                <thead>
                  <tr>
                    <th>Project</th><th>Date</th><th>Language</th>
                    <th>Text / Plan</th><th>Character images</th><th>Style images</th><th>Video</th><th>Voice</th>
                    <th>Total Tokens</th><th>Cost ₹</th><th />
                  </tr>
                </thead>
                <tbody>
                  {(projects?.items || []).length === 0 ? <tr><td colSpan={11} className="text-muted">No usage matches these filters.</td></tr> : null}
                  {(projects?.items || []).map((item) => {
                    const id = item.project?.id || item.project?.name;
                    const isOpen = open.has(id);
                    const totals = item.call_totals || {};

                    return (
                      <Fragment key={id}>
                        <tr>
                          <td>
                            {item.project?.id ? <Link to={`/projects/${item.project.id}`} title={item.project.name}>{item.project.number || item.project.name}</Link> : item.project?.name}
                            {item.project?.number ? <span className="usage-sub">{item.project.name}</span> : null}
                          </td>
                          <td>{item.project?.date || '—'}</td>
                          <td>{item.project?.language_label || '—'}</td>
                          {STEP_CHIPS.map(([key, , tone]) => <td key={key}><Chips items={item.steps?.[key]} tone={tone} /></td>)}
                          <td>{formatTokens((item.totals?.tokens_in || 0) + (item.totals?.tokens_out || 0))}</td>
                          <td>{money(item.totals?.spent_inr)}</td>
                          <td>
                            <button type="button" className="btn btn-outline-secondary btn-sm" aria-expanded={isOpen} onClick={() => toggle(id)}>
                              {isOpen ? 'Hide Calls' : 'Show Calls'}
                            </button>
                          </td>
                        </tr>
                        {isOpen ? (
                          <tr className="usage-detail">
                            <td colSpan={11}>
                              <table className="table table-sm mb-0">
                                <thead>
                                  <tr>
                                    <th>Step</th><th>AI · Model</th><th>In</th><th>Out</th>
                                    <th title="Cost of input tokens, when the call is priced per token.">In ₹</th>
                                    <th title="Cost of output tokens, when the call is priced per token.">Out ₹</th>
                                    <th title="Input plus output, or the unit price for images, seconds and characters.">Total ₹</th>
                                    <th>Time</th><th>Status</th>
                                  </tr>
                                </thead>
                                <tbody>
                                  {(item.calls || []).map((call) => {
                                    const badge = statusBadge(call.status);

                                    return (
                                      <tr key={call.id}>
                                        <td>{call.step_label} · {call.action_label}</td>
                                        <td>{call.provider_label}{call.model ? ` ${call.model}` : ''}</td>
                                        <td>
                                          {unitLine(call, 'in')}
                                          {call.cached_tokens != null ? <span className="usage-sub">Cached {formatTokens(call.cached_tokens)}</span> : null}
                                        </td>
                                        <td>
                                          {unitLine(call, 'out')}
                                          {call.reasoning_tokens != null ? <span className="usage-sub">Reasoning {formatTokens(call.reasoning_tokens)}</span> : null}
                                        </td>
                                        <td>{money(call.input_cost_inr)}</td>
                                        <td>{money(call.output_cost_inr)}</td>
                                        <td>
                                          {money(call.total_cost_inr)}
                                          {call.total_cost_usd != null ? <span className="usage-sub">{formatUsd(call.total_cost_usd)}</span> : null}
                                        </td>
                                        <td>{formatDuration(call.duration_ms)}</td>
                                        <td><span className={badge.className}>{badge.label}</span></td>
                                      </tr>
                                    );
                                  })}
                                </tbody>
                              </table>
                              <div className="usage-call-stats">
                                <div className="usage-call-stat"><div className="usage-call-stat__label">Input Tokens</div><div className="usage-call-stat__value">{formatTokens(totals.input_tokens)}</div></div>
                                <div className="usage-call-stat"><div className="usage-call-stat__label">Input Cost ₹</div><div className="usage-call-stat__value">{money(totals.input_cost_inr)}</div></div>
                                <div className="usage-call-stat"><div className="usage-call-stat__label">Output Tokens</div><div className="usage-call-stat__value">{formatTokens(totals.output_tokens)}</div></div>
                                <div className="usage-call-stat"><div className="usage-call-stat__label">Output Cost ₹</div><div className="usage-call-stat__value">{money(totals.output_cost_inr)}</div></div>
                                <div className="usage-call-stat"><div className="usage-call-stat__label">Total Cost ₹</div><div className="usage-call-stat__value">{money(totals.total_cost_inr)}</div></div>
                              </div>
                            </td>
                          </tr>
                        ) : null}
                      </Fragment>
                    );
                  })}
                </tbody>
              </table>
            </div>
          </SectionCard>

          <SectionCard
            title="By Day"
            description="Daily estimated cost (IST). Switch to tokens from provider responses."
            actions={<SegmentedControl label="Chart measure" value={chart} onChange={setChart} options={[{ value: 'cost', label: 'Cost' }, { value: 'tokens', label: 'Tokens' }]} />}
          >
            <DailyChart days={report.days || []} mode={chart} rate={report.fx?.usd_inr} />
          </SectionCard>

          <SectionCard
            as="form"
            title="Prices"
            description="Defaults are estimates. A value set in .env cannot be edited here. Saving updates the rows on screen."
            actions={(
              <button type="button" className="btn btn-outline-secondary btn-sm" aria-pressed={showAllPrices} onClick={() => setShowAllPrices((current) => !current)}>
                {showAllPrices ? 'Show Defaults' : 'Show All'}
              </button>
            )}
            onSubmit={savePrices}
          >
            <div className="d-flex flex-wrap align-items-end gap-3 mb-3">
              <label className="form-label mb-0" htmlFor="usd-inr">USD to INR
                <input id="usd-inr" className="form-control" style={{ maxWidth: 160 }} value={rate} disabled={rateLocked} onChange={(event) => setRate(event.target.value)} />
              </label>
              <span className="tag-amber">Estimated</span>
              {rateLocked ? <span className="tag-teal">Set in .env</span> : null}
            </div>
            <div className="table-responsive">
              <table className="table table-sm align-middle mb-0">
                <thead>
                  <tr>
                    <th>Provider</th><th>Model</th><th>Unit</th><th>Input USD / 1M</th><th>Output USD / 1M</th><th>Per unit</th><th>Source</th><th />
                  </tr>
                </thead>
                <tbody>
                  {shownPrices.length === 0 ? <tr><td colSpan={8} className="text-muted">No models in use yet.</td></tr> : null}
                  {shownPrices.map((row, index) => {
                    const missing = row.input_usd_per_1m == null && row.output_usd_per_1m == null && row.usd_per_unit == null;

                    return (
                      <tr key={row.key || index} className={missing ? 'usage-price-row is-missing' : ''}>
                        <td><input className="form-control form-control-sm" aria-label="Provider" value={row.provider_slug} disabled={row.locked} onChange={(event) => setPrices((current) => current.map((item) => item.key === row.key ? { ...item, provider_slug: event.target.value } : item))} /></td>
                        <td><input className="form-control form-control-sm" aria-label="Model" value={row.model} disabled={row.locked} onChange={(event) => setPrices((current) => current.map((item) => item.key === row.key ? { ...item, model: event.target.value } : item))} /></td>
                        <td><input className="form-control form-control-sm" aria-label="Unit" value={row.unit_type} disabled={row.locked} onChange={(event) => setPrices((current) => current.map((item) => item.key === row.key ? { ...item, unit_type: event.target.value } : item))} /></td>
                        <td><input className="form-control form-control-sm" aria-label="Input USD per 1M" value={row.input_usd_per_1m ?? ''} disabled={row.locked} onChange={(event) => setPrices((current) => current.map((item) => item.key === row.key ? { ...item, input_usd_per_1m: event.target.value } : item))} /></td>
                        <td><input className="form-control form-control-sm" aria-label="Output USD per 1M" value={row.output_usd_per_1m ?? ''} disabled={row.locked} onChange={(event) => setPrices((current) => current.map((item) => item.key === row.key ? { ...item, output_usd_per_1m: event.target.value } : item))} /></td>
                        <td><input className="form-control form-control-sm" aria-label="USD per unit" value={row.usd_per_unit ?? ''} disabled={row.locked} onChange={(event) => setPrices((current) => current.map((item) => item.key === row.key ? { ...item, usd_per_unit: event.target.value } : item))} /></td>
                        <td><span className={row.source === 'edited' ? 'tag-teal' : 'tag-amber'}>{sourceLabel(row.source)}</span></td>
                        <td>
                          <button
                            type="button"
                            className="btn btn-outline-secondary btn-sm"
                            disabled={row.locked}
                            onClick={() => {
                              if (!row.isNew && row.provider_slug && row.model && row.unit_type) {
                                setRemoved((current) => [...current, { provider_slug: row.provider_slug, model: row.model, unit_type: row.unit_type }]);
                              }
                              setPrices((current) => current.filter((item) => item.key !== row.key));
                            }}
                          >
                            Remove
                          </button>
                        </td>
                      </tr>
                    );
                  })}
                </tbody>
              </table>
            </div>
            <div className="d-flex gap-2 mt-3">
              <button
                type="button"
                className="btn btn-outline-secondary"
                onClick={() => setPrices((current) => [...current, { key: `new-${current.length}-${Date.now()}`, provider_slug: 'xai', model: '', unit_type: 'tokens', input_usd_per_1m: '', output_usd_per_1m: '', usd_per_unit: '', source: 'edited', locked: false, isNew: true }])}
              >
                Add Price
              </button>
              <button type="submit" className="btn btn-primary" disabled={saving}>{saving ? 'Saving…' : 'Save Prices'}</button>
            </div>
          </SectionCard>
        </>
      ) : null}
    </PageShell>
  );
}
