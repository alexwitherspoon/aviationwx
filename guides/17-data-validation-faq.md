# Data Validation & Platform Reliability: Common Questions Answered

**Status:** Draft — Full content coming soon  
**Last Updated:** 2026-12-25

---

## About This Guide

This FAQ explains how AviationWX validates weather and camera data before it reaches pilots. It answers common questions about accuracy, reliability, governance, community participation, and sustainability in plain language accessible to non-technical readers.

For deeper technical details, see the [GitHub documentation](https://github.com/alexwitherspoon/aviationwx/tree/main/docs). For installation procedures, see the numbered guides above.

---

## Quick Navigation (Planned Sections)

The full FAQ will cover these topics organized by audience concern:

### Is this safe/reliable?
- Why does capture time matter instead of processed time?
- How do you validate data from personal weather stations?
- What makes commodity sensors "aviation-safe"?
- What does "fail closed" mean practically?
- Won't showing gaps reduce usefulness?

### How does this work?
- What is sensor quorum and data fusion?
- Do you use machine learning?
- Why cross-brand compatibility matters
- How camera validation differs from sensor validation

### What happens when things go wrong?
- How are physical camera failures detected?
- What happens if all sensors at a site fail simultaneously?
- How do you distinguish network-wide degradation from local equipment failure?
- Can gradual calibration drift be caught?

### Who runs this?
- What is the governance model?
- Who decides what's standardized vs. locally flexible?
- Why does Alex retain final authority on published data?

### Who participates?
- What kind of people volunteer for AviationWX?
- How do airports get added to the network?
- What role do CFIs play?

### How is this sustainable?
- Why bare metal hosting instead of cloud services?
- How does the tiered access model work?
- What limits growth rate?

### How does this compare to other systems?
- How does AviationWX relate to FAA WeatherCams/VWOS?
- Are you trying to get FAA certification?
- How do you compare to AWOS/ASOS?
- What about Ambient Weather or hobby projects?
- What international opportunities exist?

### What should I know as a user?
- What limitations should pilots understand?
- How do I report suspected errors?
- What maintenance affects my data quality?

---

## Cross-References

| Topic | Primary Documentation | Related Guides |
|-------|----------------------|----------------|
| Timestamp integrity | SAFETY_CRITICAL_CALCULATIONS.md | Guide 08 (Camera Configuration) |
| Sensor validation | ARCHITECTURE.md, DATA_FLOW.md | Guide 09 (Weather Station Config), Guide 15 (Sensor Standards) |
| Fail-closed philosophy | SAFETY_CRITICAL_CALCULATIONS.md | Guide 13 (Using Dashboard) |
| Governance model | (To be documented) | All guides (contextual) |
| Community personas | N/A | Guide 12 (Submit New Airport) |
| Sustainability model | DEPLOYMENT.md | Guide 14 (Self-Hosting) |

---

## Contributing to This FAQ

Have a question not answered here? Open an issue or pull request:
- Keep language plain and pilot-friendly
- Prefer checklists over prose walls
- Avoid duplicating policy text across multiple documents

Email: **contact@aviationwx.org**

---

*This guide synthesizes information from GitHub technical documentation, installation guides, and operational experience into accessible answers for pilots, airport managers, grant reviewers, and curious evaluators.*