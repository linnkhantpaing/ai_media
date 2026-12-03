#!/usr/bin/env bash
# Installs the background-music separation engine (audio-separator + UVR model) used by
# "Keep background music & effects". Run on every server that runs media workers:
#
#   sudo bash deploy/install-separator.sh /var/www/ai_media
#
# Then add the printed MEDIA_SEPARATION_PYTHON line to .env, run
#   php artisan config:cache && supervisorctl restart all
# and press "Recheck readiness" in Admin → API Keys & Models.
set -euo pipefail

APP="${1:-/var/www/ai_media}"
DIR="$APP/storage/app/bin/separator"
MODELS="$DIR/models"
MODEL="UVR-MDX-NET-Inst_HQ_3.onnx"
SUDO=""
[ "$(id -u)" -ne 0 ] && SUDO="sudo"

echo "==> System packages"
$SUDO apt-get update -y
$SUDO apt-get install -y python3 python3-venv python3-dev libsndfile1

echo "==> Python environment: $DIR/.venv"
mkdir -p "$MODELS"
python3 -m venv "$DIR/.venv"
PY="$DIR/.venv/bin/python"
"$PY" -m pip install --upgrade pip wheel
# CPU-only PyTorch (much smaller than the default CUDA build).
"$PY" -m pip install torch torchaudio --index-url https://download.pytorch.org/whl/cpu
"$PY" -m pip install "audio-separator[cpu]==0.48.0" soundfile onnxruntime

echo "==> Model: $MODEL"
"$PY" - "$MODELS" <<'PYTHON'
import logging, sys
from audio_separator.separator import Separator
separator = Separator(model_file_dir=sys.argv[1], log_level=logging.WARNING)
separator.load_model(model_filename="UVR-MDX-NET-Inst_HQ_3.onnx")
print("model loaded")
PYTHON

echo "==> Check"
"$PY" -c "import sys, onnxruntime as o; o.InferenceSession(sys.argv[1], providers=['CPUExecutionProvider']); print('engine ready')" "$MODELS/$MODEL"
SHA="$(sha256sum "$MODELS/$MODEL" | cut -d' ' -f1)"
printf '{"engine":"audio-separator","version":"0.48.0","backend":"CPU","model":"%s","model_sha256":"%s","verified_at":"%s"}\n' \
  "$MODEL" "$SHA" "$(date -u +%Y-%m-%dT%H:%M:%SZ)" > "$MODELS/engine-ready.json"

OWNER="$(stat -c '%U:%G' "$APP/storage" 2>/dev/null || echo www-data:www-data)"
$SUDO chown -R "$OWNER" "$DIR"

echo
echo "Done. Add this line to $APP/.env:"
echo "MEDIA_SEPARATION_PYTHON=$PY"
echo "then: php artisan config:cache && supervisorctl restart all"
