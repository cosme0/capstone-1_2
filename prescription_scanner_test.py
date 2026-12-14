#!/usr/bin/env python3
"""
Prescription Scanner Test Script
Uses PC camera + Tesseract OCR to parse paper prescriptions.
Press 'q' to quit, 's' to capture and scan.
"""

import cv2
import pytesseract
import re
import json
import os
import shutil
import numpy as np

# ---------------------------------------------------------
# 1. Setup: Ensure Tesseract is installed and on PATH
# ---------------------------------------------------------
# Windows: chocolatey install tesseract, then add to PATH
# macOS: brew install tesseract
# Linux: sudo apt-get install tesseract-ocr

# Optional: set explicit path if tesseract not on PATH
# pytesseract.pytesseract.tesseract_cmd = r"C:\Program Files\Tesseract-OCR\tesseract.exe"
if shutil.which("tesseract") is None and os.name == "nt":
    default_path = r"C:\Program Files\Tesseract-OCR\tesseract.exe"
    if os.path.exists(default_path):
        pytesseract.pytesseract.tesseract_cmd = default_path

# ---------------------------------------------------------
# 2. Image preprocessing helpers
# ---------------------------------------------------------

def preprocess_image(image):
    """
    Preprocess a BGR image from the camera for OCR.
    - Convert to grayscale
    - Reduce noise with median blur
    - Adaptive thresholding to handle lighting variations
    - Optional: dilation/erosion to clean up
    """
    gray = cv2.cvtColor(image, cv2.COLOR_BGR2GRAY)
    denoised = cv2.medianBlur(gray, 3)
    thresh = cv2.adaptiveThreshold(
        denoised, 255, cv2.ADAPTIVE_THRESH_GAUSSIAN_C,
        cv2.THRESH_BINARY, 11, 2
    )
    # Minor morphological close to connect nearby text
    kernel = np.ones((2, 2), np.uint8)
    cleaned = cv2.morphologyEx(thresh, cv2.MORPH_CLOSE, kernel)
    return cleaned


# ---------------------------------------------------------
# 3. Text parsing: raw OCR → structured JSON
# ---------------------------------------------------------

def parse_prescription_text(text):
    """
    Extract drug, dose, quantity, frequency, prescriber from OCR output.
    This is a best-effort regex parser; adjust patterns per your prescription layout.
    """
    # Normalize whitespace
    text = " ".join(text.split())

    # --- Drug name: typically a capitalized word, possibly multi-word ---
    # Heuristic: find the longest sequence of capitalized words near the top
    drug = None
    # Look for a pattern like "Paracetamol" or "Ibuprofen 200mg"
    drug_match = re.search(r"([A-Z][a-z]+(?:\s+[A-Z][a-z]+)*)", text)
    if drug_match:
        candidate = drug_match.group(1).strip()
        # Filter out common OCR noise words
        noise_words = {"the", "and", "or", "of", "to", "in", "a", "an", "rx"}
        words = [w for w in candidate.split() if w.lower().strip(".:,") not in noise_words]
        if words:
            drug = " ".join(words)

    # --- Dose: number followed by unit (mg, g, ml, units) ---
    dose = None
    dose_match = re.search(r"(\d+(?:\.\d+)?)\s*(mg|g|ml|units?|mcg)", text, re.IGNORECASE)
    if dose_match:
        dose = f"{dose_match.group(1)}{dose_match.group(2).lower()}"

    # --- Quantity: number of tablets/capsules ---
    qty = 1
    # Patterns: "2 tablets", "1 cap", "500mg x 2", "dispense 2"
    qty_patterns = [
        r"\bx\s*(\d+)\b",  # e.g., "tablet x2"
        r"\b(\d+)\s*tablet",
        r"\b(\d+)\s*cap(sule)?",
        r"\b(\d+)\s*pill",
        r"dispense\s+(\d+)",
        r"(\d+)\s*x\s*\d+",  # e.g., "2 x 2"
    ]
    for pat in qty_patterns:
        m = re.search(pat, text, re.IGNORECASE)
        if m:
            qty = int(m.group(1))
            break

    # --- Frequency: how often ---
    frequency = None
    freq_match = re.search(
        r"every\s+(\d+)\s*(hour|hours)\b", text, re.IGNORECASE
    )
    if freq_match:
        frequency = f"every {freq_match.group(1)} {freq_match.group(2).lower()}"
    else:
        # fallback: "bid", "tid", "qid"
        freq_abbrev = re.search(r"\b(bid|tid|qid|qd)\b", text, re.IGNORECASE)
        if freq_abbrev:
            frequency = freq_abbrev.group(1).upper()

    # --- Prescriber: doctor name ---
    prescriber = None
    presc_match = re.search(r"Dr\.?\s*([A-Z][a-z]+(?:\s+[A-Z][a-z]+)*)", text)
    if presc_match:
        prescriber = f"Dr. {presc_match.group(1).strip()}"

    # Build structured JSON
    result = {
        "drug": drug,
        "dose": dose,
        "qty": qty,
        "frequency": frequency,
        "prescriber": prescriber,
        "raw_text": text.strip(),
    }
    return result


# ---------------------------------------------------------
# 4. Main loop: camera capture + OCR + display
# ---------------------------------------------------------

def main():
    # Initialize camera (0 = default webcam)
    cap = cv2.VideoCapture(0)
    if not cap.isOpened():
        print("❌ Error: Could not open webcam. Check camera index/permissions.")
        return

    print("📷 Prescription Scanner Ready")
    print("   Press 's' to capture and scan the prescription")
    print("   Press 'q' to quit")
    print("-" * 50)

    while True:
        ret, frame = cap.read()
        if not ret:
            print("❌ Failed to grab frame")
            break

        # Show the live feed
        cv2.imshow("Prescription Scanner - Live View", frame)

        key = cv2.waitKey(1) & 0xFF

        if key == ord("q"):
            break

        elif key == ord("s"):
            print("\n🔍 Capturing image for OCR...")

            # Preprocess for OCR
            processed = preprocess_image(frame)

            # Run Tesseract OCR
            try:
                raw_text = pytesseract.image_to_string(processed)
            except Exception as e:
                print(f"❌ Tesseract error: {e}")
                raw_text = ""

            print("\n--- Raw OCR Text ---")
            print(raw_text if raw_text else "(no text detected)")
            print("--------------------\n")

            # Parse into structured JSON
            parsed = parse_prescription_text(raw_text)
            print("--- Parsed Prescription ---")
            print(json.dumps(parsed, indent=2, ensure_ascii=False))
            print("-------------------------\n")

            # Optional: show the processed threshold image
            cv2.imshow("Processed (threshold)", processed)

    # Cleanup
    cap.release()
    cv2.destroyAllWindows()
    print("👋 Scanner stopped.")


if __name__ == "__main__":
    main()