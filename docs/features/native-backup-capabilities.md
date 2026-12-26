# Native Backup: capability boundary

The normal backup schema uses a fixed native dataset allowlist. Unknown dataset names (including private inbox/authentication state) are rejected rather than silently discarded or emitted. The full-only scope gate remains unchanged.

The optional, fixed deployed site adapter may validate the existing `editorial_model` only. Without a trusted compatible adapter the backup is rejected. Its schema must be preserved exactly, including supported editorial fields, and the actual native target must support it. It is not a generic plugin extension mechanism. A partial backup never includes the model.

Earlier `unified_content` / `unified_migration` payloads are **not automatically restorable** in either driver. Keep the unmodified original and use a separately verified offline migration. The old mirror is not enabled, silently dropped or auto-converted; no authority switch is part of backup restore. The same guard prevents an ordinary restore into an installation with an active or verified older mirror.

A site whose existing editorial model is a separate sidecar must not claim transactional replacement of a different current model. A fresh compatible native target or an identical existing model can be restored; otherwise the model must first be reconciled in a separate offline migration. Ordinary native restore and guarded media identity/rollback rules remain unchanged.
