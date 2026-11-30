import { useEffect, useState } from 'react';
import { fetchAnalyticsSummary, type AnalyticsSummary } from './api';

const metricDefinitions: Array<{ key: keyof AnalyticsSummary; label: string; icon: string }> = [
  { key: 'totalStudents', label: 'Students', icon: 'ST' },
  { key: 'totalRooms', label: 'Rooms', icon: 'RM' },
  { key: 'activeExeatRequests', label: 'Active exeats', icon: 'EX' },
  { key: 'medicalAlerts', label: 'Medical alerts', icon: 'HL' },
  { key: 'securityIncidents', label: 'Incidents', icon: 'IN' },
  { key: 'totalVisitors', label: 'Visitors', icon: 'VS' },
  { key: 'totalHouses', label: 'Houses', icon: 'HS' },
  { key: 'attendanceRate', label: 'Attendance rate', icon: 'AT' },
];

export default function App() {
  const [summary, setSummary] = useState<AnalyticsSummary | null>(null);
  const [error, setError] = useState('');
  const [loading, setLoading] = useState(true);

  async function loadSummary(signal?: AbortSignal) {
    setLoading(true);
    setError('');
    try {
      const result = await fetchAnalyticsSummary(signal);
      setSummary(result);
    } catch (cause) {
      if (cause instanceof DOMException && cause.name === 'AbortError') return;
      setError(cause instanceof Error ? cause.message : 'Unable to load analytics.');
    } finally {
      if (!signal?.aborted) setLoading(false);
    }
  }

  useEffect(() => {
    const controller = new AbortController();
    void loadSummary(controller.signal);
    return () => controller.abort();
  }, []);

  return (
    <main className="page-shell">
      <header className="topbar">
        <a className="brand" href="/" aria-label="Student Dormitory home">
          <span className="brand-mark">SD</span>
          <span>Student Dormitory<span className="brand-subtitle">OPERATIONS</span></span>
        </a>
        <div className="service-status"><span className={`status-dot ${error ? 'offline' : ''}`} />{error ? 'API unavailable' : 'Analytics API'}</div>
      </header>

      <section className="intro">
        <div>
          <p className="eyebrow">OVERVIEW / ANALYTICS</p>
          <h1>Dormitory snapshot</h1>
          <p className="subtitle">A live overview of student life and residence operations.</p>
        </div>
        <button className="refresh-button" type="button" onClick={() => void loadSummary()} disabled={loading}>
          <span aria-hidden="true">↻</span> {loading ? 'Refreshing…' : 'Refresh data'}
        </button>
      </section>

      {error && <div className="error-banner" role="alert"><strong>Could not load the summary.</strong><span>{error}</span></div>}

      <section className="metrics-grid" aria-label="Dormitory metrics" aria-busy={loading}>
        {metricDefinitions.map(({ key, label, icon }) => {
          const value = summary?.[key];
          const formattedValue = typeof value === 'number'
            ? key === 'attendanceRate' ? `${value}%` : new Intl.NumberFormat().format(value)
            : '—';
          return (
            <article className="metric-card" key={key}>
              <div className="metric-top"><span className="metric-icon">{icon}</span><span className="metric-kicker">CURRENT</span></div>
              <p className="metric-value">{formattedValue}</p>
              <h2>{label}</h2>
            </article>
          );
        })}
      </section>

      <footer className="page-footer">
        <span>Student Dormitory System</span>
        <span>{summary ? `Data source: ${summary.source}` : 'Connects to the FastAPI analytics service'}</span>
      </footer>
    </main>
  );
}
