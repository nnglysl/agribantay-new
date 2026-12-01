export default function MonitoringAssessmentNotes({ assessment }) {
  if (!assessment) return null
  return <>
    {assessment.coverage_description && <p>{assessment.coverage_description}</p>}
    {assessment.incomplete_data && assessment.condition !== 'Incomplete Data' && <small>Incomplete Data</small>}
  </>
}
