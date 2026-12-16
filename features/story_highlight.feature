Feature: The story highlight, as rules
  In order to share a short video of every new activity to my story
  As the owner
  I want a highlight made for each recent activity with a track, a notification when it is ready,
  and the video deleted two days later

  Rules:
    - The story highlight is one rule (docs/story-highlight.yaml), not code: an activity that
      started within the last 48 hours and has a track with coordinates gets a 15-second highlight in story size,
      marked automatic. Wornways takes the activity's file in on the same event: a render asked
      before it has (NOT_IN_LIBRARY) is asked again a minute later.
    - When it is rendered the owner is notified "Highlight ready", linking to the video; when it
      fails, "Highlight failed" with the reason.
    - Two days later the video is deleted; a video deleted already (shared and deleted from the
      admin app) counts as done.

  Background:
    Given it is "2026-12-15T08:00:00Z"
    And the services publish "activities.activity.*, wornways.video.rendered, wornways.render.failed"
    And the services offer "activities_get" with the inputs "id: ID!"
    And the services offer "activities_track" with the inputs "id: ID!, maxPoints: Int"
    And the services offer "wornways_render_status" with the inputs "id: ID!"
    And the services offer the writing tool "wornways_render" with the inputs "preset: String, size: String, activityIds: [ID!], title: String, automatic: Boolean"
    And the services offer the destructive tool "wornways_delete_video" with the inputs "id: ID!"
    And the tool "activities_get" answers:
      """
      activity: { id: a1, name: Morning ride, sport: cycling, startedAt: "2026-12-15T06:30:00.000Z" }
      """
    And the tool "activities_track" answers:
      """
      activity: { track: { points: [{ latitude: null }, { latitude: 47.1 }, { latitude: 47.2 }, { latitude: 47.3 }, { latitude: 47.4 }] } }
      """
    And the tool "wornways_render" answers:
      """
      renderVideo: { render: { id: r1, state: QUEUED } }
      """
    And the owner has the story highlight rule

  Scenario: A new ride gets its highlight, a notification, and is cleaned up two days later
    When the event "activities.activity.imported" arrives with:
      """
      id: a1
      """
    Then "wornways_render" was called with:
      """
      preset: highlight
      size: story
      activityIds: [a1]
      title: Morning ride
      automatic: true
      """
    And the run is waiting
    When the event "wornways.video.rendered" arrives with:
      """
      id: v1
      jobId: r1
      """
    Then the owner is notified "Highlight ready": "Morning ride"
    And the notification "Highlight ready" links to "/videos?video=v1"
    When 2 days pass
    Then "wornways_delete_video" was called with:
      """
      id: v1
      """
    And the run succeeded

  Scenario: A render asked before Wornways has the activity's file is asked again
    Given the tool "wornways_render" answers the userError "NOT_IN_LIBRARY" once
    When the event "activities.activity.imported" arrives with:
      """
      id: a1
      """
    Then the run is waiting
    And the owner is not notified
    When 1 minutes pass
    Then "wornways_render" was called 2 times
    And the step "render" was tried 2 times
    And the run is waiting

  Scenario: A video shared and deleted already counts as cleaned up
    Given the tool "wornways_delete_video" answers the userError "NOT_FOUND"
    And the event "activities.activity.imported" arrived with:
      """
      id: a1
      """
    And the event "wornways.video.rendered" arrived with:
      """
      id: v1
      jobId: r1
      """
    When 2 days pass
    Then the run succeeded

  Scenario: A failed render notifies with the reason
    Given the tool "wornways_render_status" answers:
      """
      render: { id: r1, state: FAILED, error: nothing matched the filters }
      """
    And the event "activities.activity.imported" arrived with:
      """
      id: a1
      """
    When the event "wornways.render.failed" arrives with:
      """
      id: r1
      """
    Then the owner is notified "Highlight failed": "Morning ride: nothing matched the filters"
    And the run is stopped
    And "wornways_delete_video" was not called

  Scenario: An old activity gets no highlight
    Given it is "2026-12-18T08:00:00Z"
    When the event "activities.activity.imported" arrives with:
      """
      id: a1
      """
    Then "wornways_render" was not called
    And the run is stopped

  Scenario: An activity without a track gets no highlight
    Given the tool "activities_track" answers:
      """
      activity: { track: null }
      """
    When the event "activities.activity.imported" arrives with:
      """
      id: a1
      """
    Then "wornways_render" was not called

  Scenario: An indoor activity, points without coordinates, gets no highlight
    Given the tool "activities_track" answers:
      """
      activity: { track: { points: [{ latitude: null }, { latitude: null }, { latitude: null }, { latitude: null }, { latitude: null }] } }
      """
    When the event "activities.activity.imported" arrives with:
      """
      id: a1
      """
    Then "wornways_render" was not called
