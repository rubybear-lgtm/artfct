{{- define "artfct.name" -}}
{{- .Release.Name | trunc 40 | trimSuffix "-" -}}
{{- end -}}

{{- define "artfct.selector" -}}
app.kubernetes.io/name: artfct
app.kubernetes.io/instance: {{ .root.Release.Name }}
app.kubernetes.io/component: {{ .component }}
{{- end -}}

{{- define "artfct.labels" -}}
{{ include "artfct.selector" . }}
app.kubernetes.io/version: {{ .root.Chart.AppVersion | quote }}
app.kubernetes.io/managed-by: {{ .root.Release.Service }}
helm.sh/chart: {{ .root.Chart.Name }}-{{ .root.Chart.Version }}
{{- end -}}

{{- define "artfct.meta" -}}
name: {{ include "artfct.name" .root }}-{{ .component }}
labels:
  {{- include "artfct.labels" . | nindent 2 }}
{{- end -}}

{{/* Pod settings that every workload shares. */}}
{{- define "artfct.pod" -}}
automountServiceAccountToken: false
{{- with .root.Values.images.pullSecrets }}
imagePullSecrets:
  {{- toYaml . | nindent 2 }}
{{- end }}
{{- with .root.Values.tolerations }}
tolerations:
  {{- toYaml . | nindent 2 }}
{{- end }}
{{- with .root.Values.affinity }}
affinity:
  {{- toYaml . | nindent 2 }}
{{- end }}
{{- end -}}

{{/* The container settings of the "restricted" Pod Security Standard. */}}
{{- define "artfct.container" -}}
allowPrivilegeEscalation: false
readOnlyRootFilesystem: true
capabilities:
  drop: [ALL]
{{- end -}}

{{- define "artfct.appUrl" -}}
https://{{ required "appHost is required" .Values.appHost }}
{{- end -}}

{{- define "artfct.originSuffix" -}}
.{{ required "artifactDomain is required" .Values.artifactDomain | trimPrefix "." }}
{{- end -}}

{{- define "artfct.polisHost" -}}
{{- if .Values.polis.enabled -}}
{{ required "polis.host is required while polis.enabled is true" .Values.polis.host }}
{{- end -}}
{{- end -}}

{{/* Environment for every role of the web image. */}}
{{- define "artfct.webEnv" -}}
{{- $name := include "artfct.name" . -}}
envFrom:
  - secretRef: { name: {{ .Values.secrets.shared | quote }} }
  - secretRef: { name: {{ .Values.secrets.app | quote }} }
env:
  - { name: APP_URL, value: {{ include "artfct.appUrl" . | quote }} }
  - { name: ARTFCT_ARTIFACT_ORIGIN_SUFFIX, value: {{ include "artfct.originSuffix" . | quote }} }
  - { name: ARTFCT_WORKER_BASE_URL, value: "http://{{ $name }}-engine:8080" }
  - { name: ARTFCT_WORKER_PUBLIC_BASE_URL, value: {{ include "artfct.appUrl" . | quote }} }
  - { name: ORG_JWT_ISSUER, value: {{ include "artfct.appUrl" . | quote }} }
  - { name: ORG_JWT_AUDIENCE, value: artfct-engine }
  - { name: ARTFCT_REGULATED_MODE, value: {{ .Values.regulatedMode | quote }} }
  - { name: ARTFCT_ARTIFACT_DB_ENABLED, value: {{ .Values.artifactData | quote }} }
  - { name: DB_CONNECTION, value: pgsql }
  - { name: DB_HOST, value: {{ required "database.host is required" .Values.database.host | quote }} }
  - { name: DB_PORT, value: {{ .Values.database.port | quote }} }
  - { name: DB_DATABASE, value: {{ .Values.database.name | quote }} }
  - { name: DB_USERNAME, value: {{ .Values.database.username | quote }} }
  - { name: DB_SSLMODE, value: {{ .Values.database.sslMode | quote }} }
  - { name: QUEUE_CONNECTION, value: database }
  - { name: SESSION_DRIVER, value: database }
  - { name: CACHE_STORE, value: database }
  - { name: INDEXING_ENABLED, value: {{ .Values.renderer.enabled | quote }} }
  - { name: INDEXING_RENDERER_URL, value: "http://{{ $name }}-renderer:3000" }
  - { name: OCTANE_WORKERS, value: {{ .Values.web.workers | quote }} }
  {{- if .Values.polis.enabled }}
  - { name: POLIS_BASE_URL, value: "https://{{ include "artfct.polisHost" . }}" }
  - { name: POLIS_INTERNAL_URL, value: "http://{{ $name }}-polis:5225" }
  - { name: POLIS_WEBHOOK_URL, value: "http://{{ $name }}-web:8080/webhooks/polis" }
  {{- end }}
  {{- range $key, $value := .Values.web.env }}
  - { name: {{ $key }}, value: {{ $value | quote }} }
  {{- end }}
{{- end -}}
