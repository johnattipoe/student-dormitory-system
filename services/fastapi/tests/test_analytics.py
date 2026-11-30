import sys
from pathlib import Path

sys.path.insert(0, str(Path(__file__).resolve().parents[1]))

from fastapi.testclient import TestClient

from app.config import settings
from app.routes import analytics as analytics_routes
from main import app

client = TestClient(
    app,
    headers={"Authorization": f"Bearer {settings.api_token}"} if settings.api_token else {},
)


def test_root_status():
    response = client.get("/")
    assert response.status_code == 200
    assert response.json()["status"] == "running"
    assert response.json()["app"] == settings.app_name


def test_health_status():
    response = client.get("/health")
    assert response.status_code == 200
    assert response.json() == {"status": "ok", "service": "student-dormitory-api"}


def test_analytics_summary_returns_firestore_summary(monkeypatch):
    expected = {
        "totalStudents": 12,
        "activeExeatRequests": 2,
        "medicalAlerts": 1,
        "securityIncidents": 3,
        "status": "live",
        "source": "firestore",
    }
    monkeypatch.setattr(analytics_routes, "analytics_summary", lambda: expected)

    response = client.get("/analytics/summary")
    assert response.status_code == 200
    assert response.json() == expected


def test_analytics_returns_service_unavailable_on_unhandled_error(monkeypatch):
    def fail():
        raise RuntimeError("Firestore unavailable")

    monkeypatch.setattr(analytics_routes, "student_stats", fail)
    response = client.get("/analytics/students")

    assert response.status_code == 503
    assert "Firestore student statistics" in response.json()["detail"]
