'use strict';

function createSnapshotTracker() {
  let request = 0;
  let lastRequest = 0;
  let version = null;
  let resetSequence = 0;

  return {
    begin() {
      return ++request;
    },
    reset() {
      lastRequest = request;
      resetSequence = request;
      version = null;
    },
    canClose(sequence) {
      return sequence > resetSequence && sequence >= lastRequest;
    },
    accept(payload, sequence) {
      if (sequence <= resetSequence) {
        return false;
      }

      const nextVersion = payload.shared_snapshot_version;
      if (!Number.isSafeInteger(nextVersion)) {
        return version === null;
      }
      if (version !== null && (nextVersion < version || (nextVersion === version && sequence <= lastRequest))) {
        return false;
      }

      version = nextVersion;
      lastRequest = Math.max(lastRequest, sequence);
      return true;
    },
  };
}

function safeSnapshot(payload, time = Date.now()) {
  if (!Number.isSafeInteger(payload?.shared_snapshot_version) || payload?.round?.phase !== 'betting') {
    return payload;
  }

  const validThrough = Math.min(Date.parse(payload.round.locks_at), payload.shared_snapshot_valid_until * 1000);
  if (Number.isFinite(validThrough) && time < validThrough) {
    return payload;
  }

  return { ...payload, round: { ...payload.round, phase: 'locked', countdown_seconds: 0 } };
}

function walletRefreshEvent(payload, previous = null) {
  if (!Number.isSafeInteger(payload?.shared_snapshot_version)) {
    return null;
  }
  const revision = payload.shared_wallet_revision || 0;
  if (previous ? revision <= (previous.shared_wallet_revision || 0) : revision === 0 && !payload.shared_wallet_round) {
    return null;
  }

  return { round_key: payload.shared_wallet_round ?? payload.round?.round_key ?? null };
}

module.exports = { createSnapshotTracker, safeSnapshot, walletRefreshEvent };
