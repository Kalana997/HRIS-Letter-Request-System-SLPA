# SLPA HRIS Letter Request System

An HR portal for Sri Lanka Ports Authority employees to request employment letters. Employees register and wait for administrator approval before signing in. Administrators review employee accounts and letter requests, manage templates, and generate letters.

## Technology stack

- Frontend - Vue and Vite
- Backend - Laravel API
- Database - MongoDB

## Employee registration and letter requests

1. An employee submits the registration form with their account and employment details.
2. The API validates the application and creates an inactive account pending review.
3. An administrator approves or rejects the application. A rejected applicant can correct and resubmit it.
4. An approved employee signs in, selects an available letter type, and submits a request.
5. An administrator reviews the request and generates the letter. The employee can track the request and access the approved document through the portal.

## Local setup

See the [backend setup guide](backend/README.md) and the [frontend setup guide](frontend/README.md). Use [the example configuration](backend/.env.example) to create a local backend `.env` file. Keep credentials and real employee data local. Use fictional employee details and a test mailbox when demonstrating the workflow.
