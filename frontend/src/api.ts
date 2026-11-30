export interface AnalyticsSummary {
  totalStudents: number;
  activeExeatRequests: number;
  medicalAlerts: number;
  securityIncidents: number;
  totalVisitors: number;
  totalRooms: number;
  totalHouses: number;
  attendanceRate: number;
  status: string;
  source: string;
}

const apiBaseUrl = (import.meta.env.VITE_API_BASE_URL || '/api').replace(/\/$/, '');

export async function fetchAnalyticsSummary(signal?: AbortSignal): Promise<AnalyticsSummary> {
  const response = await fetch(`${apiBaseUrl}/analytics/summary`, {
    headers: { Accept: 'application/json' },
    signal,
  });

  if (!response.ok) {
    if (response.status === 401) {
      throw new Error('The API requires authentication. Configure a trusted server-side proxy; never put the service token in frontend code.');
    }
    throw new Error(`Analytics API returned HTTP ${response.status}.`);
  }

  return response.json() as Promise<AnalyticsSummary>;
}
